<?php
require_once __DIR__ . '/LanguageProfile.php';

/**
 * Lexer - Phase 1: Lexical Analysis.
 *
 * Reads raw source text and produces:
 *   - tokens       : [no, lexeme, type, line, col]
 *   - errors       : lexical errors with position
 *   - symbols      : lexical-level symbol table (every distinct identifier)
 *   - stats        : token counts per type
 *
 * Token types: KEYWORD, IDENTIFIER, INTEGER_CONSTANT, FLOAT_CONSTANT, BOOLEAN_CONSTANT,
 *              NULL_CONSTANT, STRING, CHARACTER, OPERATOR, DELIMITER, COMMENT,
 *              PREPROCESSOR (C/C++), ANNOTATION (Java).
 */
class Lexer
{
    private array $profile;
    private array $keywords;
    private array $operators;      // sorted longest-first
    private array $delims;
    private string $src = '';
    private int $len = 0;
    private int $pos = 0;
    private int $line = 1;
    private int $lineStart = 0;
    private array $tokens = [];
    private array $errors = [];

    public function __construct(string $language)
    {
        $this->profile   = LanguageProfile::get($language);
        $this->keywords  = array_flip($this->profile['keywords']);
        $ops = $this->profile['operators'];
        usort($ops, fn($a, $b) => strlen($b) <=> strlen($a));
        $this->operators = $ops;
        $this->delims    = array_flip($this->profile['delimiters']);
    }

    public function tokenize(string $source): array
    {
        $this->src = str_replace(["\r\n", "\r"], "\n", $source);
        $this->len = strlen($this->src);
        $this->pos = 0; $this->line = 1; $this->lineStart = 0;
        $this->tokens = []; $this->errors = [];
        $isJava = $this->profile['id'] === 'java';

        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];

            // ---- whitespace -------------------------------------------------------
            if ($c === "\n") { $this->pos++; $this->line++; $this->lineStart = $this->pos; continue; }
            if ($c === ' ' || $c === "\t" || $c === "\f" || $c === "\v") { $this->pos++; continue; }

            $startLine = $this->line;
            $startCol  = $this->pos - $this->lineStart + 1;

            // ---- comments ---------------------------------------------------------
            if ($c === '/' && $this->peek(1) === '/') {
                $end = strpos($this->src, "\n", $this->pos);
                $end = $end === false ? $this->len : $end;
                $this->emit('COMMENT', substr($this->src, $this->pos, $end - $this->pos), $startLine, $startCol);
                $this->pos = $end;
                continue;
            }
            if ($c === '/' && $this->peek(1) === '*') {
                $end = strpos($this->src, '*/', $this->pos + 2);
                if ($end === false) {
                    $text = substr($this->src, $this->pos);
                    $this->error($startLine, $startCol, 'Unterminated block comment (missing */)', '/*');
                    $this->emit('COMMENT', $text, $startLine, $startCol);
                    $this->consume($text);
                } else {
                    $text = substr($this->src, $this->pos, $end + 2 - $this->pos);
                    $this->emit('COMMENT', $text, $startLine, $startCol);
                    $this->consume($text);
                }
                continue;
            }

            // ---- preprocessor directive (C / C++) --------------------------------
            if ($c === '#') {
                if ($this->profile['preprocessor'] && $this->onlyWhitespaceBefore()) {
                    $end = $this->pos;
                    while ($end < $this->len) {
                        $nl = strpos($this->src, "\n", $end);
                        if ($nl === false) { $end = $this->len; break; }
                        if ($nl > 0 && $this->src[$nl - 1] === '\\') { $end = $nl + 1; continue; } // line continuation
                        $end = $nl; break;
                    }
                    $text = rtrim(substr($this->src, $this->pos, $end - $this->pos));
                    $this->emit('PREPROCESSOR', $text, $startLine, $startCol);
                    $this->consume(substr($this->src, $this->pos, $end - $this->pos));
                } else {
                    $this->error($startLine, $startCol, $this->profile['preprocessor']
                        ? "Stray '#' in program (preprocessor directives must start a line)"
                        : "Illegal character '#'", '#');
                    $this->pos++;
                }
                continue;
            }

            // ---- annotation (Java) -----------------------------------------------
            if ($c === '@') {
                if ($this->profile['annotations'] && preg_match('/\G@[A-Za-z_][A-Za-z0-9_.]*/', $this->src, $m, 0, $this->pos)) {
                    $this->emit('ANNOTATION', $m[0], $startLine, $startCol);
                    $this->pos += strlen($m[0]);
                } else {
                    $this->error($startLine, $startCol, "Illegal character '@'", '@');
                    $this->pos++;
                }
                continue;
            }

            // ---- identifiers / keywords -----------------------------------------
            if (ctype_alpha($c) || $c === '_' || $c === '$' || ($isJava && ord($c) >= 0x80)) {
                preg_match('/\G[A-Za-z_$\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $this->src, $m, 0, $this->pos);
                $word = $m[0];
                if (!$isJava && preg_match('/[\x80-\xff]/', $word)) {
                    $this->error($startLine, $startCol, "Illegal non-ASCII character in identifier '$word'", $word);
                }
                if (isset($this->profile['literals'][$word])) {
                    $this->emit($this->profile['literals'][$word], $word, $startLine, $startCol);
                } elseif (isset($this->keywords[$word])) {
                    $this->emit('KEYWORD', $word, $startLine, $startCol);
                } else {
                    $this->emit('IDENTIFIER', $word, $startLine, $startCol);
                }
                $this->pos += strlen($word);
                continue;
            }

            // ---- numbers ---------------------------------------------------------
            if (ctype_digit($c) || ($c === '.' && ctype_digit($this->peek(1)))) {
                $this->lexNumber($startLine, $startCol);
                continue;
            }

            // ---- string literal ---------------------------------------------------
            if ($c === '"') {
                if ($isJava && substr($this->src, $this->pos, 3) === '"""') {
                    $end = strpos($this->src, '"""', $this->pos + 3);
                    if ($end === false) {
                        $text = substr($this->src, $this->pos);
                        $this->error($startLine, $startCol, 'Unterminated text block (missing closing """)', '"""');
                    } else {
                        $text = substr($this->src, $this->pos, $end + 3 - $this->pos);
                    }
                    $this->emit('STRING', $text, $startLine, $startCol);
                    $this->consume($text);
                    continue;
                }
                $this->lexQuoted('"', 'STRING', $startLine, $startCol);
                continue;
            }

            // ---- character literal -----------------------------------------------
            if ($c === "'") {
                $this->lexQuoted("'", 'CHARACTER', $startLine, $startCol);
                continue;
            }

            // ---- operators -------------------------------------------------------
            $matched = null;
            foreach ($this->operators as $op) {
                if (substr($this->src, $this->pos, strlen($op)) === $op) { $matched = $op; break; }
            }
            if ($matched !== null) {
                $this->emit('OPERATOR', $matched, $startLine, $startCol);
                $this->pos += strlen($matched);
                continue;
            }

            // ---- delimiters ------------------------------------------------------
            if (isset($this->delims[$c])) {
                $this->emit('DELIMITER', $c, $startLine, $startCol);
                $this->pos++;
                continue;
            }

            // ---- anything else is a lexical error --------------------------------
            $bad = $c;
            if (ord($c) >= 0xC0) { // swallow a whole UTF-8 sequence
                preg_match('/\G[\xC0-\xFF][\x80-\xBF]*/', $this->src, $m, 0, $this->pos);
                $bad = $m[0];
            }
            $shown = ord($c) < 32 ? sprintf('0x%02X', ord($c)) : $bad;
            $this->error($startLine, $startCol, "Illegal character '$shown'", $bad);
            $this->pos += strlen($bad);
        }

        return [
            'tokens'  => $this->tokens,
            'errors'  => $this->errors,
            'symbols' => $this->buildSymbolTable(),
            'stats'   => $this->stats(),
        ];
    }

    // ---------------------------------------------------------------- helpers
    private function peek(int $n): string
    {
        return $this->src[$this->pos + $n] ?? '';
    }

    private function onlyWhitespaceBefore(): bool
    {
        for ($i = $this->pos - 1; $i >= 0 && $this->src[$i] !== "\n"; $i--) {
            if ($this->src[$i] !== ' ' && $this->src[$i] !== "\t") return false;
        }
        return true;
    }

    private function emit(string $type, string $lexeme, int $line, int $col): void
    {
        $this->tokens[] = ['no' => count($this->tokens) + 1, 'lexeme' => $lexeme, 'type' => $type, 'line' => $line, 'col' => $col];
    }

    private function error(int $line, int $col, string $msg, string $lexeme = '', string $severity = 'error'): void
    {
        $this->errors[] = ['line' => $line, 'col' => $col, 'message' => $msg, 'lexeme' => $lexeme, 'severity' => $severity];
    }

    /** Advance pos over $text, maintaining line/column bookkeeping for multi-line tokens. */
    private function consume(string $text): void
    {
        $nl = substr_count($text, "\n");
        if ($nl > 0) {
            $this->line += $nl;
            $this->lineStart = $this->pos + strrpos($text, "\n") + 1;
        }
        $this->pos += strlen($text);
    }

    private function lexNumber(int $line, int $col): void
    {
        $isJava = $this->profile['id'] === 'java';
        $us = $isJava ? '_' : '';
        $suffix = $this->profile['suffixes'];
        $patterns = [
            ['INTEGER_CONSTANT', '/\G0[xX][0-9a-fA-F' . $us . ']+[' . $suffix . ']*/'],
            ['INTEGER_CONSTANT', '/\G0[bB][01' . $us . ']+[' . $suffix . ']*/'],
            ['FLOAT_CONSTANT',   '/\G(?:[0-9' . $us . ']+\.[0-9' . $us . ']*|\.[0-9' . $us . ']+)(?:[eE][+-]?[0-9]+)?[' . $suffix . ']*/'],
            ['FLOAT_CONSTANT',   '/\G[0-9' . $us . ']+[eE][+-]?[0-9]+[' . $suffix . ']*/'],
            ['INTEGER_CONSTANT', '/\G[0-9' . $us . ']+[' . $suffix . ']*/'],
        ];
        $type = null; $text = '';
        foreach ($patterns as [$t, $re]) {
            if (preg_match($re, $this->src, $m, 0, $this->pos)) { $type = $t; $text = $m[0]; break; }
        }
        if ($type === null) { // e.g. "0x" with no digits
            preg_match('/\G[0-9A-Za-z_.]+/', $this->src, $m, 0, $this->pos);
            $text = $m[0];
            $this->error($line, $col, "Malformed numeric constant '$text'", $text);
            $this->emit('INTEGER_CONSTANT', $text, $line, $col);
            $this->pos += strlen($text);
            return;
        }
        // A number glued to letters/underscores or a second '.' is malformed: 12abc, 1.2.3, 0x1G
        $after = $this->src[$this->pos + strlen($text)] ?? '';
        $after2 = $this->src[$this->pos + strlen($text) + 1] ?? '';
        if ($after !== '' && (ctype_alpha($after) || $after === '_' || ($after === '.' && ctype_digit($after2)))) {
            preg_match('/\G[0-9A-Za-z_.]+/', $this->src, $m, 0, $this->pos);
            $text = $m[0];
            $this->error($line, $col, "Malformed numeric constant '$text'", $text);
        }
        $this->emit($type, $text, $line, $col);
        $this->pos += strlen($text);
    }

    private function lexQuoted(string $q, string $type, int $line, int $col): void
    {
        $i = $this->pos + 1;
        $closed = false;
        while ($i < $this->len) {
            $ch = $this->src[$i];
            if ($ch === '\\') { $i += 2; continue; }
            if ($ch === "\n") break;
            if ($ch === $q) { $closed = true; $i++; break; }
            $i++;
        }
        $i = min($i, $this->len);
        $text = substr($this->src, $this->pos, $i - $this->pos);
        if (!$closed) {
            $what = $type === 'STRING' ? 'string' : 'character';
            $this->error($line, $col, "Unterminated $what literal (missing closing $q)", $text);
        } elseif ($type === 'CHARACTER') {
            $body = substr($text, 1, -1);
            $units = preg_match('/^(?:\\\\(?:x[0-9a-fA-F]+|u[0-9a-fA-F]{4}|[0-7]{1,3}|.)|[^\\\\])$/s', $body) ? 1 : strlen($body);
            if ($body === '') {
                $this->error($line, $col, 'Empty character constant', $text);
            } elseif ($units > 1 && !preg_match('/^[\xC0-\xFF][\x80-\xBF]*$/', $body)) {
                if ($this->profile['id'] === 'java') {
                    $this->error($line, $col, "Unclosed character literal / too many characters in $text (use a String with double quotes)", $text);
                } else {
                    $this->error($line, $col, "Multi-character constant $text (use a string with double quotes)", $text, 'warning');
                }
            }
        }
        $this->emit($type, $text, $line, $col);
        $this->pos = $i;
    }

    // -------------------------------------------------------------- symbol table
    private function buildSymbolTable(): array
    {
        $toks = array_values(array_filter($this->tokens, fn($t) => $t['type'] !== 'COMMENT' && $t['type'] !== 'PREPROCESSOR' && $t['type'] !== 'ANNOTATION'));
        $types = array_flip($this->profile['types']);
        $known = array_flip($this->profile['knownTypes']);
        $mods  = array_flip($this->profile['modifiers']);
        $table = [];
        $declType = null; $declDepth = 0; $depth = 0;

        $isTypeTok = function (array $t) use ($types, $known): bool {
            return ($t['type'] === 'KEYWORD' && isset($types[$t['lexeme']])) || ($t['type'] === 'IDENTIFIER' && isset($known[$t['lexeme']]));
        };

        foreach ($toks as $i => $t) {
            $lx = $t['lexeme'];
            if ($t['type'] === 'DELIMITER') {
                if ($lx === '(') $depth++;
                elseif ($lx === ')') { $depth--; if ($declType !== null && $depth < $declDepth) $declType = null; }
                elseif ($lx === ';' || $lx === '{' || $lx === '}') { $declType = null; }
                continue;
            }
            if ($t['type'] !== 'IDENTIFIER') continue;

            $prev = $toks[$i - 1] ?? null;
            $next = $toks[$i + 1] ?? null;
            $category = null; $dtype = null;

            // walk back over '*', '&', '[]' to find a type token
            $j = $i - 1; $ptr = '';
            while ($j >= 0 && ($toks[$j]['lexeme'] === '*' || $toks[$j]['lexeme'] === '&' || $toks[$j]['lexeme'] === '&&')) { $ptr .= $toks[$j]['lexeme']; $j--; }
            if ($j >= 1 && $toks[$j]['lexeme'] === ']' && $toks[$j - 1]['lexeme'] === '[') { $ptr .= '[]'; $j -= 2; }
            if ($j >= 0 && $toks[$j]['lexeme'] === '>') { // generic: List<String> x
                $k = $j; $d = 0;
                while ($k >= 0) { if ($toks[$k]['lexeme'] === '>') $d++; elseif ($toks[$k]['lexeme'] === '<') { $d--; if ($d === 0) break; } $k--; }
                if ($k >= 1 && $toks[$k - 1]['type'] === 'IDENTIFIER' && isset($known[$toks[$k - 1]['lexeme']])) {
                    $dtype = $toks[$k - 1]['lexeme'] . '<...>' . $ptr; $category = 'declaration';
                }
            }
            if ($category === null && $j >= 0 && $isTypeTok($toks[$j])) {
                $dtype = $toks[$j]['lexeme'] . $ptr; $category = 'declaration';
            }
            if ($category === null && $prev && in_array($prev['lexeme'], ['class','struct','enum','union','interface'], true)) {
                $category = 'type name'; $dtype = $prev['lexeme'];
            }
            if ($category === null && $prev && $prev['type'] === 'IDENTIFIER' && $next && in_array($next['lexeme'], ['=', ';', ',', '[', ')'], true)
                && $depth === 0 && !isset($mods[$prev['lexeme']])) {
                $dtype = $prev['lexeme']; $category = 'declaration'; // user-defined type
            }
            if ($category === null && $declType !== null && $prev && $prev['lexeme'] === ',' && $depth === $declDepth) {
                $category = 'declaration'; $dtype = $declType;
            }
            if ($category === null && $prev && in_array($prev['lexeme'], ['.', '->', '::'], true)) {
                $category = 'member';
            }
            if ($category === 'declaration') {
                if ($next && $next['lexeme'] === '(') $category = 'function';
                else { $declType = $dtype; $declDepth = $depth; }
            } elseif ($category === null && $next && $next['lexeme'] === '(') {
                $category = 'function call';
            }
            $category = $category ?? 'identifier';

            if (!isset($table[$lx])) {
                $table[$lx] = ['name' => $lx, 'category' => $category, 'type' => $dtype ?? '-', 'line' => $t['line'], 'col' => $t['col'], 'count' => 0, 'lines' => []];
            } else {
                // promote a generic first sighting to a declaration when we meet one later
                $rank = ['identifier' => 0, 'member' => 0, 'function call' => 1, 'type name' => 2, 'function' => 3, 'declaration' => 3];
                if ($rank[$category] > $rank[$table[$lx]['category']]) {
                    $table[$lx]['category'] = $category; $table[$lx]['type'] = $dtype ?? '-';
                }
            }
            $table[$lx]['count']++;
            if (!in_array($t['line'], $table[$lx]['lines'], true)) $table[$lx]['lines'][] = $t['line'];
        }
        return array_values($table);
    }

    private function stats(): array
    {
        $s = [];
        foreach ($this->tokens as $t) $s[$t['type']] = ($s[$t['type']] ?? 0) + 1;
        ksort($s);
        return $s;
    }
}
