<?php
require_once __DIR__ . '/LanguageProfile.php';
require_once __DIR__ . '/Node.php';

class SyntaxFault extends Exception
{
    public int $tline;
    public int $tcol;
    public function __construct(string $msg, int $line, int $col)
    {
        parent::__construct($msg);
        $this->tline = $line;
        $this->tcol = $col;
    }
}

/**
 * Parser - Phase 2: Syntax Analysis (recursive descent, one engine for C / C++ / Java).
 *
 * Grammar (simplified EBNF; language-specific parts are enabled by the language profile):
 *
 *   program      := { item }
 *   item         := preprocessor | import | using | namespace | template item | typedef
 *                 | record | function | var_decl ';'
 *   record       := ('class'|'struct'|'union'|'enum'|'interface') [name] [bases] '{' members '}'
 *   function     := type name '(' params ')' ( block | ';' )
 *   statement    := block | if | while | do-while | for | foreach | switch | return | break
 *                 | continue | try | throw | var_decl ';' | expr ';' | ';'
 *   expression   := assignment { ',' assignment }
 *   assignment   := ternary [ assign_op assignment ]
 *   ternary      := binary [ '?' expression ':' ternary ]
 *   binary       := unary { bin_op unary }           (precedence climbing, 10 levels)
 *   unary        := ('+'|'-'|'!'|'~'|'*'|'&'|'++'|'--') unary | sizeof | new | delete | cast | postfix
 *   postfix      := primary { '(' args ')' | '[' expr ']' | ('.'|'->') name | '++' | '--' }
 *   primary      := literal | identifier | '(' expression ')' | this
 *
 * Child order per AST node type:
 *   Program[items]  FunctionDecl[Block?]  ClassDecl[members]  VarDecl[Declarator...]  Declarator[init?]
 *   Block[stmts]  If[cond,then,else?]  While[cond,body]  DoWhile[body,cond]  For[init,cond,update,body]
 *   ForEach[iterable,body]  Switch[expr,Case...]  Case[label|Empty,stmts...]  Return[expr?]
 *   Try[Resources,Block,Catch...,Finally?]  Catch[Block]  ExprStmt[expr]
 *   Binary/Assign[l,r]  Unary/Postfix/Cast[e]  Ternary[c,a,b]  Call[callee,args...]  Index[base,idx]  Member[obj]
 */
class Parser
{
    private array $profile;
    private string $lang;
    private array $t = [];
    private int $p = 0;
    private array $errors = [];
    private array $known = [];
    private array $typeWords;
    private array $modifierSet;

    private const ASSIGN_OPS = ['=', '+=', '-=', '*=', '/=', '%=', '&=', '|=', '^=', '<<=', '>>=', '>>>='];
    private const BIN_PREC = [
        '||' => 1, '&&' => 2, '|' => 3, '^' => 4, '&' => 5, '==' => 6, '!=' => 6,
        '<' => 7, '>' => 7, '<=' => 7, '>=' => 7, '<<' => 8, '>>' => 8, '>>>' => 8,
        '+' => 9, '-' => 9, '*' => 10, '/' => 10, '%' => 10,
    ];

    public function __construct(string $language)
    {
        $this->lang = $language;
        $this->profile = LanguageProfile::get($language);
        $this->typeWords = array_flip($this->profile['types']);
        $this->modifierSet = array_flip(array_diff($this->profile['modifiers'], $this->profile['types']));
    }

    public function parse(array $tokens): array
    {
        $this->t = array_values(array_filter($tokens, fn($k) => $k['type'] !== 'COMMENT' && $k['type'] !== 'ANNOTATION'));
        $last = $this->t ? end($this->t) : ['line' => 1, 'col' => 1];
        $this->t[] = ['no' => 0, 'lexeme' => '<end of file>', 'type' => 'EOF', 'line' => $last['line'], 'col' => $last['col'] + 1];
        $this->p = 0;
        $this->errors = [];
        $this->known = array_flip($this->profile['knownTypes']);
        $this->prescan();

        $items = [];
        while (!$this->atEof()) {
            $start = $this->p;
            try {
                $n = $this->parseItem('global', null);
                if ($n) $items[] = $n;
            } catch (SyntaxFault $e) {
                $this->record($e);
                $this->syncTopLevel();
            }
            if ($this->p === $start) $this->p++; // guarantee progress
        }
        $root = new Node('Program', 1, strtoupper($this->lang), ['language' => $this->lang], $items);
        return ['ast' => $root, 'errors' => $this->errors];
    }

    // ============================================================ token helpers
    private function atEof(): bool { return $this->t[$this->p]['type'] === 'EOF'; }
    private function cur(): array { return $this->t[$this->p]; }
    private function la(int $n = 1): array { return $this->t[min($this->p + $n, count($this->t) - 1)]; }
    private function adv(): array { $k = $this->t[$this->p]; if ($k['type'] !== 'EOF') $this->p++; return $k; }

    private function is(string $lx, int $n = 0): bool
    {
        $k = $this->la($n);
        return $k['lexeme'] === $lx && ($k['type'] === 'KEYWORD' || $k['type'] === 'OPERATOR' || $k['type'] === 'DELIMITER');
    }
    private function isIdent(int $n = 0): bool { return $this->la($n)['type'] === 'IDENTIFIER'; }
    private function accept(string $lx): bool { if ($this->is($lx)) { $this->adv(); return true; } return false; }

    private function expect(string $lx, string $context = ''): array
    {
        if ($this->is($lx)) return $this->adv();
        $this->failExpected("'$lx'" . ($context ? " $context" : ''), in_array($lx, [';', ')', '}', ']'], true));
    }

    private function failExpected(string $what, bool $reportAtPrevious = false): void
    {
        $c = $this->cur();
        $found = $c['type'] === 'EOF' ? 'end of file' : "'" . $this->shorten($c['lexeme']) . "'";
        $line = $c['line']; $col = $c['col'];
        if ($reportAtPrevious && $this->p > 0 && $c['line'] > $this->t[$this->p - 1]['line']) {
            $pv = $this->t[$this->p - 1];
            $line = $pv['line']; $col = $pv['col'] + strlen($pv['lexeme']);
        }
        throw new SyntaxFault("Syntax error: expected $what but found $found", $line, $col);
    }

    private function fail(string $msg): void
    {
        $c = $this->cur();
        throw new SyntaxFault("Syntax error: $msg", $c['line'], $c['col']);
    }

    private function shorten(string $s): string { return strlen($s) > 30 ? substr($s, 0, 27) . '...' : $s; }

    private function record(SyntaxFault $e): void
    {
        $key = $e->tline . ':' . $e->tcol;
        foreach ($this->errors as $x) if ($x['line'] . ':' . $x['col'] === $key) return;
        $this->errors[] = ['line' => $e->tline, 'col' => $e->tcol, 'message' => $e->getMessage(), 'severity' => 'error'];
    }

    /** Skip to a safe point after an error inside a block: after ';' or before '}'. */
    private function syncStatement(): void
    {
        $startLine = $this->p > 0 ? $this->t[$this->p - 1]['line'] : $this->cur()['line'];
        while (!$this->atEof()) {
            if ($this->is(';')) { $this->adv(); return; }
            if ($this->is('}')) return;
            if ($this->is('{')) return;
            $c = $this->cur();
            // a new line that starts like a statement, after a line that ended like one, means a ';' was probably forgotten
            if ($this->p > 0 && $c['line'] > $this->t[$this->p - 1]['line'] && $c['line'] > $startLine && $this->endsLikeStatement($this->t[$this->p - 1])
                && ($c['type'] === 'IDENTIFIER' || ($c['type'] === 'KEYWORD' && !in_array($c['lexeme'], ['else', 'instanceof'], true)))) return;
            if ($c['line'] > $startLine && $c['type'] === 'KEYWORD' && in_array($c['lexeme'],
                ['if','for','while','do','return','switch','break','continue','int','char','float','double','long','short','bool','boolean','void','try'], true)) return;
            $this->adv();
        }
    }

    private function endsLikeStatement(array $k): bool
    {
        if (in_array($k['type'], ['IDENTIFIER', 'INTEGER_CONSTANT', 'FLOAT_CONSTANT', 'STRING', 'CHARACTER', 'BOOLEAN_CONSTANT', 'NULL_CONSTANT'], true)) return true;
        return in_array($k['lexeme'], [')', ']', '++', '--'], true) && $k['type'] !== 'STRING';
    }

    private function syncTopLevel(): void
    {
        $depth = 0;
        while (!$this->atEof()) {
            if ($this->is('{')) $depth++;
            elseif ($this->is('}')) { $depth--; if ($depth <= 0) { $this->adv(); $this->accept(';'); return; } }
            elseif ($this->is(';') && $depth <= 0) { $this->adv(); return; }
            $this->adv();
        }
    }

    // ================================================================ pre-scan
    /** Collect user-declared type names (class/struct/enum/interface/typedef/type params) before parsing. */
    private function prescan(): void
    {
        $n = count($this->t);
        for ($i = 0; $i < $n - 1; $i++) {
            $k = $this->t[$i];
            if ($k['type'] !== 'KEYWORD') continue;
            if (in_array($k['lexeme'], ['class', 'struct', 'enum', 'union', 'interface'], true)) {
                $j = $i + 1;
                if ($this->t[$j]['lexeme'] === 'class' || $this->t[$j]['lexeme'] === 'struct') $j++;
                if (($this->t[$j]['type'] ?? '') === 'IDENTIFIER') $this->known[$this->t[$j]['lexeme']] = true;
            } elseif ($k['lexeme'] === 'typedef') {
                $depth = 0; $lastIdent = null;
                for ($j = $i + 1; $j < $n; $j++) {
                    $lx = $this->t[$j]['lexeme'];
                    if ($lx === '{') $depth++;
                    elseif ($lx === '}') $depth--;
                    elseif ($lx === ';' && $depth <= 0) break;
                    elseif ($this->t[$j]['type'] === 'IDENTIFIER' && $depth === 0) $lastIdent = $lx;
                }
                if ($lastIdent) $this->known[$lastIdent] = true;
            }
        }
    }

    // ================================================================== types
    private function leadingModifiers(): int
    {
        $n = 0;
        while ($this->la($n)['type'] === 'KEYWORD' && isset($this->modifierSet[$this->la($n)['lexeme']])) $n++;
        return $n;
    }

    /**
     * Try to parse a type at the current position. Returns null (and restores position) on failure.
     * $certain = the context guarantees a type is here (params, fields, casts after '(' ...), so any identifier is accepted.
     */
    private function tryType(bool $certain = false): ?array
    {
        $save = $this->p;
        $mods = []; $isConst = false; $isStatic = false;
        while ($this->cur()['type'] === 'KEYWORD' && isset($this->modifierSet[$this->cur()['lexeme']])) {
            $lx = $this->adv()['lexeme'];
            $mods[] = $lx;
            if ($lx === 'const' || $lx === 'final' || $lx === 'constexpr') $isConst = true;
            if ($lx === 'static') $isStatic = true;
        }
        $base = ''; $c = $this->cur();

        if ($c['type'] === 'KEYWORD' && in_array($c['lexeme'], ['struct', 'class', 'enum', 'union'], true) && $this->lang !== 'java') {
            $kw = $this->adv()['lexeme'];
            if (!$this->isIdent()) { $this->p = $save; return null; }
            $base = $kw . ' ' . $this->adv()['lexeme'];
        } elseif ($c['type'] === 'KEYWORD' && isset($this->typeWords[$c['lexeme']])) {
            $w = [];
            while ($this->cur()['type'] === 'KEYWORD' && isset($this->typeWords[$this->cur()['lexeme']])) $w[] = $this->adv()['lexeme'];
            $base = implode(' ', $w);
            // "unsigned"/"signed" alone mean int; "long"/"short" alone mean int-like
            $base = preg_replace('/^(unsigned|signed)$/', '$1 int', $base);
        } elseif ($c['type'] === 'IDENTIFIER') {
            $chain = $this->qualifiedChain();
            $first = explode(strpos($chain, '::') !== false ? '::' : '.', $chain)[0];
            $parts = preg_split('/::|\./', $chain);
            $lastPart = end($parts);
            $accept = $certain || isset($this->known[$lastPart]) || isset($this->known[$first]) && $first === 'std' && $this->isIdent()
                || $this->isIdent() || $first === 'std' && $this->isIdent();
            if (!$accept && $this->is('<') && isset($this->known[$lastPart])) $accept = true;
            if (!$accept && $this->lang === 'java' && isset($this->known[$first]) && ($this->is('<') || $this->isIdent())) $accept = true; // Map.Entry<K,V> e
            if (!$accept) { $this->p = $save; return null; }
            $base = $chain;
            if ($this->is('<')) {
                $args = $this->scanTypeArgs();
                if ($args === null) {
                    if (isset($this->known[$lastPart]) || $certain) { $this->p = $save; return null; }
                    $this->p = $save; return null;
                }
                $base .= $args;
                while ($this->is('::') && $this->isIdent(1)) { $this->adv(); $base .= '::' . $this->adv()['lexeme']; }
            }
        } else {
            $this->p = $save;
            return null;
        }

        $ptr = 0; $ref = false; $arr = 0;
        while (true) {
            if ($this->is('*')) { $ptr++; $this->adv(); }
            elseif ($this->is('&') || $this->is('&&')) { $ref = true; $this->adv(); }
            elseif ($this->is('const') || $this->is('final')) { $this->adv(); }
            else break;
        }
        while ($this->is('[') && $this->is(']', 1)) { $this->adv(); $this->adv(); $arr++; }

        $text = ($isConst && $this->lang !== 'java' ? 'const ' : '') . $base . str_repeat('*', $ptr) . str_repeat('[]', $arr);
        return ['text' => $text, 'base' => $base, 'ptr' => $ptr, 'ref' => $ref, 'arr' => $arr,
                'const' => $isConst, 'static' => $isStatic, 'mods' => $mods];
    }

    /** Name or qualified name: a::b::c  (or a.b.c in Java) - consumes IDENT { (::|.) IDENT }. */
    private function qualifiedChain(): string
    {
        $name = $this->adv()['lexeme'];
        while (true) {
            if ($this->is('::') && $this->isIdent(1)) { $this->adv(); $name .= '::' . $this->adv()['lexeme']; }
            elseif ($this->lang === 'java' && $this->is('.') && $this->isIdent(1) && !$this->is('(', 2)) { $this->adv(); $name .= '.' . $this->adv()['lexeme']; }
            else break;
        }
        return $name;
    }

    /** Consume a balanced <...> template/generic argument list; null (position restored) if it is not one. */
    private function scanTypeArgs(): ?string
    {
        $save = $this->p; $depth = 0; $text = '';
        while (!$this->atEof()) {
            $k = $this->cur();
            $lx = $k['lexeme'];
            if ($lx === '<' && $k['type'] === 'OPERATOR') $depth++;
            elseif ($lx === '>') $depth--;
            elseif ($lx === '>>') $depth -= 2;
            elseif ($k['type'] === 'IDENTIFIER' || ($k['type'] === 'KEYWORD' && (isset($this->typeWords[$lx]) || in_array($lx, ['const','struct','class','extends','super','unsigned','signed'], true)))
                || in_array($lx, [',', '::', '*', '&', '?', '[', ']', '.'], true) || $k['type'] === 'INTEGER_CONSTANT') { /* ok */ }
            else { $this->p = $save; return null; }
            $text .= ($text !== '' && ctype_alnum(substr($text, -1)) && ctype_alnum($lx[0]) ? ' ' : '') . $lx;
            $this->adv();
            if ($depth < 0) { $this->p = $save; return null; }
            if ($depth === 0) return $text;
        }
        $this->p = $save;
        return null;
    }

    /** Skip a '<...>' parameter list after template / generic declarations; remember its names as types. */
    private function skipTypeParams(): void
    {
        if (!$this->is('<')) return;
        $depth = 0;
        while (!$this->atEof()) {
            $k = $this->adv(); $lx = $k['lexeme'];
            if ($lx === '<') $depth++;
            elseif ($lx === '>') $depth--;
            elseif ($lx === '>>') $depth -= 2;
            elseif ($k['type'] === 'IDENTIFIER') $this->known[$lx] = true;
            elseif ($lx === ';' || $lx === '{') { $this->p--; return; }
            if ($depth <= 0) return;
        }
    }

    // ============================================================ declarations
    private function parseItem(string $ctx, ?string $cls): ?Node
    {
        $c = $this->cur();
        $line = $c['line'];

        if ($c['type'] === 'PREPROCESSOR') { $this->adv(); return new Node('Preprocessor', $line, $c['lexeme'], ['text' => $c['lexeme']]); }
        if ($this->accept(';')) return null;

        if ($this->lang === 'java' && ($this->is('package') || $this->is('import'))) {
            $kw = $this->adv()['lexeme']; $txt = [];
            while (!$this->atEof() && !$this->is(';')) $txt[] = $this->adv()['lexeme'];
            $this->expect(';', "at end of $kw declaration");
            return new Node($kw === 'import' ? 'Import' : 'Package', $line, implode('', $txt), ['name' => implode('', $txt)]);
        }
        if ($this->lang === 'java' && $ctx === 'class' && $this->is('{')) return $this->parseBlock();                // initializer block
        if ($this->lang === 'java' && $ctx === 'class' && $this->is('static') && $this->is('{', 1)) { $this->adv(); return $this->parseBlock(); }

        if ($this->lang === 'cpp') {
            if ($this->is('using')) {
                $txt = [];
                while (!$this->atEof() && !$this->is(';')) $txt[] = $this->adv()['lexeme'];
                $this->expect(';', 'after using declaration');
                return new Node('Using', $line, implode(' ', array_slice($txt, 1)), ['text' => implode(' ', $txt)]);
            }
            if ($this->is('namespace')) {
                $this->adv(); $name = $this->isIdent() ? $this->adv()['lexeme'] : '';
                $this->expect('{', 'to open namespace');
                $items = [];
                while (!$this->atEof() && !$this->is('}')) {
                    $s = $this->p;
                    try { $n = $this->parseItem('global', null); if ($n) $items[] = $n; }
                    catch (SyntaxFault $e) { $this->record($e); $this->syncTopLevel(); }
                    if ($this->p === $s) $this->p++;
                }
                $this->expect('}', 'to close namespace');
                return new Node('Namespace', $line, $name, ['name' => $name], $items);
            }
            if ($this->is('template')) {
                $this->adv();
                if (!$this->is('<')) $this->fail("expected '<' after 'template'");
                $this->skipTypeParams();
                return $this->parseItem($ctx, $cls);
            }
            if ($this->is('extern') && $this->la()['type'] === 'STRING') {
                $this->adv(); $this->adv();
                if ($this->accept('{')) {
                    $items = [];
                    while (!$this->atEof() && !$this->is('}')) { $n = $this->parseItem('global', null); if ($n) $items[] = $n; }
                    $this->expect('}');
                    return new Node('LinkageBlock', $line, '"C"', [], $items);
                }
            }
            if ($this->is('static_assert')) {
                while (!$this->atEof() && !$this->is(';')) $this->adv();
                $this->expect(';');
                return null;
            }
            if ($ctx === 'class' && ($this->is('public') || $this->is('private') || $this->is('protected')) && $this->is(':', 1)) {
                $this->adv(); $this->adv(); return null;
            }
            if ($this->is('friend')) $this->adv();
        }

        if ($this->is('typedef')) return $this->parseTypedef();

        // record definition (possibly after Java modifiers)
        $m = $this->lang === 'java' ? $this->leadingModifiers() : 0;
        $kw = $this->la($m);
        $isRecordKw = $kw['type'] === 'KEYWORD' && (
            ($this->lang === 'java' && in_array($kw['lexeme'], ['class', 'interface', 'enum'], true))
            || ($this->lang !== 'java' && in_array($kw['lexeme'], ['class', 'struct', 'union', 'enum'], true)));
        if ($isRecordKw) {
            // "struct Foo x;" / "enum Color c;" are declarations, not definitions
            $q = $m + 1;
            if ($this->la($q)['lexeme'] === 'class' || $this->la($q)['lexeme'] === 'struct') $q++;
            $named = $this->la($q)['type'] === 'IDENTIFIER';
            $afterName = $this->la($named ? $q + 1 : $q);
            $isDef = in_array($afterName['lexeme'], ['{', ':', ';', '<', 'extends', 'implements'], true) || ($this->lang === 'java');
            if ($isDef) {
                for ($i = 0; $i < $m; $i++) $this->adv();
                return $this->parseRecord();
            }
        }

        // constructors / destructors
        $n = $this->leadingModifiers();
        if ($cls !== null && $this->isIdent($n) && $this->la($n)['lexeme'] === $cls && $this->is('(', $n + 1)) {
            $mods = [];
            for ($i = 0; $i < $n; $i++) $mods[] = $this->adv()['lexeme'];
            $name = $this->adv()['lexeme'];
            return $this->parseFunctionRest('', $name, $line, $cls, true, $mods);
        }
        if ($this->lang === 'cpp' && $cls !== null && $this->la($n)['lexeme'] === '~' && $this->isIdent($n + 1)) {
            $mods = [];
            for ($i = 0; $i < $n; $i++) $mods[] = $this->adv()['lexeme'];
            $this->adv(); $name = '~' . $this->adv()['lexeme'];
            return $this->parseFunctionRest('', $name, $line, $cls, true, $mods);
        }
        if ($this->lang === 'java' && $this->is('<')) $this->skipTypeParams(); // generic method <T>
        if ($this->lang === 'java' && $n > 0 && $this->la($n)['lexeme'] === '<') {
            for ($i = 0; $i < $n; $i++) $this->adv();
            $this->skipTypeParams();
        }

        $ty = $this->tryType(true);
        if (!$ty) $this->fail("unexpected '" . $this->shorten($this->cur()['lexeme']) . "' - expected a declaration");

        // out-of-class constructor / destructor: Foo::Foo(...)
        if ($this->is('(') && strpos($ty['base'], '::') !== false) {
            $parts = explode('::', $ty['base']);
            return $this->parseFunctionRest('', $ty['base'], $line, $parts[count($parts) - 2] ?? null, true, $ty['mods']);
        }

        // name
        if ($this->lang === 'cpp' && $this->is('operator')) {
            $this->adv(); $name = 'operator';
            if ($this->is('(') && $this->is(')', 1)) { $this->adv(); $this->adv(); $name .= '()'; }
            elseif ($this->is('[') && $this->is(']', 1)) { $this->adv(); $this->adv(); $name .= '[]'; }
            else $name .= $this->adv()['lexeme'];
        } elseif ($this->isIdent()) {
            $name = $this->qualifiedChain();
        } else {
            $this->failExpected('a name in declaration', true);
        }

        if ($this->is('(') && $ctx !== 'local') {
            return $this->parseFunctionRest($ty['text'], $name, $line, $cls, false, $ty['mods']);
        }
        $decl = $this->parseDeclarators($ty, $name, $line, $ctx);
        $this->expect(';', 'after declaration');
        return $decl;
    }

    private function parseTypedef(): Node
    {
        $line = $this->adv()['line'];
        $inner = null;
        if (($this->is('struct') || $this->is('union') || $this->is('enum')) &&
            ($this->is('{', 1) || ($this->isIdent(1) && $this->is('{', 2)))) {
            $inner = $this->parseRecord(true);
        } else {
            $ty = $this->tryType(true);
            if (!$ty) $this->fail("expected a type after 'typedef'");
        }
        $names = [];
        while (!$this->atEof() && !$this->is(';')) {
            $k = $this->adv();
            if ($k['type'] === 'IDENTIFIER') $names[] = $k['lexeme'];
        }
        $this->expect(';', 'after typedef');
        foreach ($names as $n) $this->known[$n] = true;
        $alias = $names ? end($names) : '?';
        return new Node('Typedef', $line, $alias, ['name' => $alias], $inner ? [$inner] : []);
    }

    /** class / struct / union / enum / interface definition. Current token is the keyword. */
    private function parseRecord(bool $noSemicolon = false): Node
    {
        $line = $this->cur()['line'];
        $kind = $this->adv()['lexeme'];
        if (($kind === 'enum') && ($this->is('class') || $this->is('struct'))) $this->adv();
        $name = '';
        if ($this->isIdent()) $name = $this->adv()['lexeme'];
        $this->known[$name] = true;
        $bases = [];
        if ($this->is('<')) $this->skipTypeParams();
        if ($this->lang === 'cpp' && $this->accept(':')) {
            do {
                while ($this->is('public') || $this->is('private') || $this->is('protected') || $this->is('virtual')) $this->adv();
                $b = $this->tryType(true);
                if (!$b) $this->fail('expected a base class name');
                $bases[] = $b['base'];
            } while ($this->accept(','));
        }
        if ($this->lang === 'java') {
            if ($this->accept('extends') || false) {
                do { $b = $this->tryType(true); if (!$b) $this->fail('expected a class name after extends'); $bases[] = $b['base']; } while ($this->accept(','));
            }
            if ($this->accept('implements')) {
                do { $b = $this->tryType(true); if (!$b) $this->fail('expected an interface name after implements'); $bases[] = $b['base']; } while ($this->accept(','));
            }
        }
        $node = new Node('ClassDecl', $line, "$kind $name", ['name' => $name, 'kind' => $kind, 'bases' => $bases]);

        if (!$this->is('{')) {
            if ($this->lang !== 'java' && $this->is(';')) { $this->adv(); $node->attrs['forward'] = true; return $node; }
            $this->failExpected("'{' to start the body of $kind '$name'");
        }
        $open = $this->adv();
        $members = [];
        if ($kind === 'enum') {
            $enumerators = [];
            while (!$this->atEof() && !$this->is('}') && !$this->is(';')) {
                if (!$this->isIdent()) $this->failExpected('an enumerator name');
                $en = $this->adv(); $enumerators[] = $en['lexeme'];
                if ($this->accept('=')) $this->parseAssign();
                elseif ($this->is('(')) $this->parseArgs();
                if ($this->is('{') && $this->lang === 'java') $this->skipBalanced('{', '}');
                if (!$this->accept(',')) break;
            }
            $node->attrs['enumerators'] = $enumerators;
            $node->detail = "$kind $name {" . implode(', ', $enumerators) . '}';
            if ($this->lang === 'java' && $this->accept(';')) $this->parseMembers($node, $name);
        } else {
            $this->parseMembers($node, $name);
        }
        if (!$this->is('}')) {
            throw new SyntaxFault("Syntax error: expected '}' to close $kind '$name' opened at line {$open['line']} but found " .
                ($this->atEof() ? 'end of file' : "'" . $this->shorten($this->cur()['lexeme']) . "'"), $this->cur()['line'], $this->cur()['col']);
        }
        $this->adv();

        if ($this->lang !== 'java' && !$noSemicolon) {
            if (!$this->is(';')) { // "struct P {...} a, *b;"
                $ty = ['text' => $kind . ' ' . $name, 'base' => $kind . ' ' . $name, 'ptr' => 0, 'ref' => false, 'arr' => 0, 'const' => false, 'static' => false, 'mods' => []];
                $first = null;
                if ($this->isIdent() || $this->is('*')) {
                    $v = $this->parseDeclarators($ty, null, $line, 'global');
                    $this->expect(';', 'after struct/class definition');
                    return new Node('Group', $line, '', [], [$node, $v]);
                }
            }
            $this->expect(';', "after $kind definition");
        } else {
            $this->accept(';');
        }
        return $node;
    }

    private function parseMembers(Node $node, string $name): void
    {
        while (!$this->atEof() && !$this->is('}')) {
            $s = $this->p;
            try {
                $m = $this->parseItem('class', $name);
                if ($m) $node->children[] = $m;
            } catch (SyntaxFault $e) {
                $this->record($e);
                $this->syncMember();
            }
            if ($this->p === $s) $this->p++;
        }
    }

    private function syncMember(): void
    {
        $depth = 0;
        while (!$this->atEof()) {
            if ($this->is('{')) $depth++;
            elseif ($this->is('}')) { if ($depth === 0) return; $depth--; if ($depth === 0) { $this->adv(); return; } }
            elseif ($this->is(';') && $depth === 0) { $this->adv(); return; }
            $this->adv();
        }
    }

    private function skipBalanced(string $open, string $close): void
    {
        $depth = 0;
        while (!$this->atEof()) {
            if ($this->is($open)) $depth++;
            elseif ($this->is($close)) { $depth--; if ($depth === 0) { $this->adv(); return; } }
            $this->adv();
        }
    }

    private function parseFunctionRest(string $ret, string $name, int $line, ?string $cls, bool $isCtor, array $mods): Node
    {
        $params = $this->parseParams();
        // trailing specifiers
        $isPure = false;
        while (true) {
            if ($this->is('const') || $this->is('noexcept') || $this->is('override') || $this->is('final')) { $this->adv(); continue; }
            if ($this->lang === 'java' && $this->is('throws')) {
                $this->adv();
                do { if (!$this->tryType(true)) $this->fail('expected exception type after throws'); } while ($this->accept(','));
                continue;
            }
            if ($this->is('=') && ($this->la()['lexeme'] === '0' || $this->is('default', 1) || $this->is('delete', 1))) { $this->adv(); $this->adv(); $isPure = true; continue; }
            break;
        }
        if ($this->lang === 'cpp' && $isCtor && $this->is(':')) { // member initializer list
            $this->adv();
            do {
                if (!$this->isIdent()) $this->failExpected('a member name in initializer list');
                $this->qualifiedChain();
                if ($this->is('(')) $this->parseArgs();
                elseif ($this->is('{')) $this->skipBalanced('{', '}');
                else $this->failExpected("'(' in member initializer");
            } while ($this->accept(','));
        }
        $attrs = ['name' => $name, 'retType' => $ret === '' ? 'void' : $ret, 'params' => $params, 'cls' => $cls, 'isCtor' => $isCtor, 'mods' => $mods, 'proto' => true];
        $sig = array_map(fn($p) => trim($p['type'] . ' ' . $p['name']), $params);
        $node = new Node('FunctionDecl', $line, ($ret === '' ? '' : $ret . ' ') . $name . '(' . implode(', ', $sig) . ')', $attrs);
        if ($this->is('{')) {
            $node->attrs['proto'] = false;
            $node->children[] = $this->parseBlock();
        } elseif ($this->is(';')) {
            $this->adv();
        } else {
            $this->failExpected("'{' or ';' after function declarator", true);
        }
        return $node;
    }

    private function parseParams(): array
    {
        $this->expect('(', 'to start the parameter list');
        $params = [];
        if ($this->accept(')')) return $params;
        if ($this->is('void') && $this->is(')', 1)) { $this->adv(); $this->adv(); return $params; }
        while (true) {
            if ($this->is('...')) { $this->adv(); $params[] = ['type' => '...', 'name' => '', 'variadic' => true, 'default' => false, 'line' => $this->cur()['line']]; break; }
            $ty = $this->tryType(true);
            if (!$ty) $this->fail("expected a parameter type but found '" . $this->shorten($this->cur()['lexeme']) . "'");
            $variadic = false;
            if ($this->lang === 'java' && $this->is('.') && $this->is('.', 1) && $this->is('.', 2)) { $this->adv(); $this->adv(); $this->adv(); $variadic = true; $ty['text'] .= '[]'; }
            $name = ''; $line = $this->cur()['line'];
            if ($this->isIdent()) $name = $this->adv()['lexeme'];
            elseif ($this->is('(')) { $this->skipBalanced('(', ')'); $name = '(fnptr)'; if ($this->is('(')) $this->skipBalanced('(', ')'); }
            while ($this->is('[')) { $this->skipBalanced('[', ']'); $ty['text'] .= '[]'; }
            $hasDefault = false;
            if ($this->accept('=')) { $this->parseAssign(); $hasDefault = true; }
            $params[] = ['type' => $ty['text'], 'name' => $name, 'variadic' => $variadic, 'default' => $hasDefault, 'line' => $line, 'const' => $ty['const']];
            if (!$this->accept(',')) break;
        }
        $this->expect(')', 'to close the parameter list');
        return $params;
    }

    /** Parse "name [dims] [= init] { , declarator }" given the already-parsed type. Does not consume ';'. */
    private function parseDeclarators(array $ty, ?string $firstName, int $line, string $ctx): Node
    {
        $decls = [];
        $first = true;
        while (true) {
            $ptr = 0; $ref = false;
            if ($first && $firstName !== null) { $name = $firstName; $ptr = $ty['ptr']; $ref = $ty['ref']; $dline = $line; }
            else {
                while ($this->is('*')) { $ptr++; $this->adv(); }
                if ($this->is('&')) { $ref = true; $this->adv(); }
                if (!$this->isIdent()) $this->failExpected('a variable name in declaration', true);
                $dline = $this->cur()['line'];
                $name = $this->adv()['lexeme'];
                if ($first) { $ptr += $ty['ptr']; $ref = $ref || $ty['ref']; }
            }
            $first = false;
            $dims = $ty['arr']; $dimNodes = []; $unsized = false;
            while ($this->is('[')) {
                $this->adv();
                if ($this->is(']')) $unsized = true; else $dimNodes[] = $this->parseAssign();
                $this->expect(']', 'to close array dimension');
                $dims++;
            }
            $kids = []; $hasInit = false; $ctor = false;
            if ($this->accept('=')) {
                $hasInit = true;
                $kids[] = $this->is('{') ? $this->parseInitList() : $this->parseAssign();
            } elseif ($this->lang === 'cpp' && $this->is('{')) {
                $hasInit = true; $kids[] = $this->parseInitList();
            } elseif ($this->lang === 'cpp' && $this->is('(')) {
                $hasInit = true; $ctor = true;
                $args = $this->parseArgs();
                $kids[] = new Node('CtorArgs', $dline, '', ['argc' => count($args)], $args);
            }
            $label = str_repeat('*', $ptr) . $name . str_repeat('[]', max(0, $dims - $ty['arr'])) . ($hasInit ? ' = ...' : '');
            $decls[] = new Node('Declarator', $dline, $label, [
                'name' => $name, 'ptr' => $ptr, 'ref' => $ref, 'dims' => $dims, 'hasInit' => $hasInit, 'ctor' => $ctor, 'unsized' => $unsized,
            ], array_merge($dimNodes, $kids));
            if (!$this->accept(',')) break;
        }
        return new Node('VarDecl', $line, $ty['text'], [
            'typeName' => $ty['text'], 'base' => $ty['base'], 'const' => $ty['const'], 'static' => $ty['static'], 'mods' => $ty['mods'],
        ], $decls);
    }

    private function parseInitList(): Node
    {
        $line = $this->expect('{')['line'];
        $items = [];
        while (!$this->atEof() && !$this->is('}')) {
            $items[] = $this->is('{') ? $this->parseInitList() : $this->parseAssign();
            if (!$this->accept(',')) break;
        }
        $this->expect('}', 'to close initializer list');
        return new Node('InitList', $line, '{...}', [], $items);
    }

    // ================================================================ statements
    private function parseBlock(): Node
    {
        $open = $this->expect('{', 'to start a block');
        $stmts = [];
        while (!$this->atEof() && !$this->is('}')) {
            $s = $this->p;
            try {
                $st = $this->parseStatement();
                if ($st) $stmts[] = $st;
            } catch (SyntaxFault $e) {
                $this->record($e);
                $this->syncStatement();
            }
            if ($this->p === $s) $this->p++;
        }
        if (!$this->is('}')) {
            throw new SyntaxFault("Syntax error: expected '}' to close the block opened at line {$open['line']} but reached end of file",
                $this->cur()['line'], $this->cur()['col']);
        }
        $this->adv();
        return new Node('Block', $open['line'], '', [], $stmts);
    }

    private function looksLikeDeclaration(): bool
    {
        $c = $this->cur();
        if ($c['type'] === 'KEYWORD') {
            if (isset($this->typeWords[$c['lexeme']]) || isset($this->modifierSet[$c['lexeme']])) {
                // C++ "int(x)" style expressions are not statements; modifiers/types start declarations
                return true;
            }
            return false;
        }
        if ($c['type'] !== 'IDENTIFIER') return false;
        $save = $this->p;
        $ty = $this->tryType(false);
        $ok = false;
        if ($ty) {
            $ok = $this->isIdent() && in_array($this->la(1)['lexeme'], ['=', ';', ',', '[', '(', ':', ')', '{'], true);
            if ($ok && $this->is('(', 1) && $this->lang !== 'cpp') $ok = false;
        }
        $this->p = $save;
        return $ok;
    }

    private function parseStatement(): ?Node
    {
        $c = $this->cur(); $line = $c['line'];

        if ($this->is('{')) return $this->parseBlock();
        if ($this->accept(';')) return new Node('Empty', $line);
        if ($c['type'] === 'PREPROCESSOR') { $this->adv(); return new Node('Preprocessor', $line, $c['lexeme']); }

        if ($c['type'] === 'KEYWORD') {
            switch ($c['lexeme']) {
                case 'if': return $this->parseIf();
                case 'while': return $this->parseWhile();
                case 'do': return $this->parseDoWhile();
                case 'for': return $this->parseFor();
                case 'switch': return $this->parseSwitch();
                case 'return': {
                    $this->adv();
                    $kids = [];
                    if (!$this->is(';')) $kids[] = $this->parseExpr();
                    $this->expect(';', "after 'return' statement");
                    return new Node('Return', $line, '', [], $kids);
                }
                case 'break': case 'continue': {
                    $kw = $this->adv()['lexeme'];
                    if ($this->isIdent()) $this->adv(); // labelled break/continue
                    $this->expect(';', "after '$kw'");
                    return new Node(ucfirst($kw), $line);
                }
                case 'goto': {
                    $this->adv();
                    $lab = $this->isIdent() ? $this->adv()['lexeme'] : $this->failExpected('a label after goto');
                    $this->expect(';', "after 'goto'");
                    return new Node('Goto', $line, $lab, ['label' => $lab]);
                }
                case 'try': return $this->parseTry();
                case 'throw': {
                    $this->adv();
                    $kids = [];
                    if (!$this->is(';')) $kids[] = $this->parseExpr();
                    $this->expect(';', "after 'throw' statement");
                    return new Node('Throw', $line, '', [], $kids);
                }
                case 'struct': case 'class': case 'union': case 'enum': case 'typedef': case 'using': case 'namespace': case 'interface': case 'static_assert':
                    return $this->parseItem('local', null);
                case 'else':
                    $this->fail("'else' without a matching 'if'");
                    break;
                case 'case': case 'default':
                    $this->fail("'" . $c['lexeme'] . "' label outside of a switch statement");
                    break;
            }
        }
        // labelled statement
        if ($c['type'] === 'IDENTIFIER' && $this->is(':', 1) && !$this->is('::', 1)) {
            $lab = $this->adv()['lexeme']; $this->adv();
            $inner = $this->is('}') ? new Node('Empty', $line) : $this->parseStatement();
            return new Node('Label', $line, $lab, ['label' => $lab], $inner ? [$inner] : []);
        }
        if ($this->lang === 'java' && $this->is('final') || $this->looksLikeDeclaration()) {
            if ($this->lang === 'java' && ($this->is('final'))) { /* fallthrough: local final var */ }
            $ty = $this->tryType(true);
            if (!$ty) $this->fail('expected a type in declaration');
            if (!$this->isIdent()) $this->failExpected('a variable name in declaration', true);
            $name = $this->adv()['lexeme'];
            $decl = $this->parseDeclarators($ty, $name, $line, 'local');
            $this->expect(';', 'after declaration');
            return $decl;
        }
        $e = $this->parseExpr();
        $this->expect(';', 'after expression');
        return new Node('ExprStmt', $line, '', [], [$e]);
    }

    private function parseCondition(string $kw): Node
    {
        $this->expect('(', "after '$kw'");
        $cond = $this->parseExpr();
        $this->expect(')', "after $kw condition");
        return $cond;
    }

    private function parseIf(): Node
    {
        $line = $this->adv()['line'];
        $cond = $this->parseCondition('if');
        $then = $this->parseStatement() ?? new Node('Empty', $line);
        $kids = [$cond, $then];
        if ($this->accept('else')) $kids[] = $this->parseStatement() ?? new Node('Empty', $line);
        return new Node('If', $line, count($kids) === 3 ? '(with else)' : '', [], $kids);
    }

    private function parseWhile(): Node
    {
        $line = $this->adv()['line'];
        $cond = $this->parseCondition('while');
        $body = $this->parseStatement() ?? new Node('Empty', $line);
        return new Node('While', $line, '', [], [$cond, $body]);
    }

    private function parseDoWhile(): Node
    {
        $line = $this->adv()['line'];
        $body = $this->parseStatement() ?? new Node('Empty', $line);
        $this->expect('while', "after the body of 'do'");
        $cond = $this->parseCondition('while');
        $this->expect(';', "after 'do-while'");
        return new Node('DoWhile', $line, '', [], [$body, $cond]);
    }

    private function parseFor(): Node
    {
        $line = $this->adv()['line'];
        $this->expect('(', "after 'for'");
        $init = new Node('Empty', $line);
        if (!$this->is(';')) {
            if ($this->looksLikeDeclaration() || $this->is('final')) {
                $save = $this->p;
                $ty = $this->tryType(true);
                if ($ty && $this->isIdent() && $this->is(':', 1)) {
                    $var = $this->adv()['lexeme']; $this->adv();
                    $iter = $this->parseExpr();
                    $this->expect(')', "after 'for' range");
                    $body = $this->parseStatement() ?? new Node('Empty', $line);
                    return new Node('ForEach', $line, $ty['text'] . ' ' . $var, ['varType' => $ty['text'], 'varName' => $var, 'varLine' => $line], [$iter, $body]);
                }
                $this->p = $save;
                $ty = $this->tryType(true);
                if (!$this->isIdent()) $this->failExpected('a variable name in for-initializer', true);
                $name = $this->adv()['lexeme'];
                $init = $this->parseDeclarators($ty, $name, $line, 'local');
            } else {
                $init = new Node('ExprStmt', $line, '', [], [$this->parseExpr()]);
            }
        }
        $this->expect(';', "after 'for' initializer");
        $cond = $this->is(';') ? new Node('Empty', $line) : $this->parseExpr();
        $this->expect(';', "after 'for' condition");
        $upd = $this->is(')') ? new Node('Empty', $line) : $this->parseExpr();
        $this->expect(')', "to close 'for' header");
        $body = $this->parseStatement() ?? new Node('Empty', $line);
        return new Node('For', $line, '', [], [$init, $cond, $upd, $body]);
    }

    private function parseSwitch(): Node
    {
        $line = $this->adv()['line'];
        $subject = $this->parseCondition('switch');
        $open = $this->expect('{', "to open the 'switch' body");
        $kids = [$subject];
        while (!$this->atEof() && !$this->is('}')) {
            $cl = $this->cur()['line'];
            if ($this->accept('case')) {
                $label = $this->parseTernary();
                $this->expect(':', "after 'case' label");
                $case = new Node('Case', $cl, 'case', ['default' => false], [$label]);
            } elseif ($this->accept('default')) {
                $this->expect(':', "after 'default'");
                $case = new Node('Case', $cl, 'default', ['default' => true], [new Node('Empty', $cl)]);
            } else {
                $this->failExpected("'case' or 'default' inside switch");
            }
            while (!$this->atEof() && !$this->is('case') && !$this->is('default') && !$this->is('}')) {
                $s = $this->p;
                try { $st = $this->parseStatement(); if ($st) $case->children[] = $st; }
                catch (SyntaxFault $e) { $this->record($e); $this->syncStatement(); }
                if ($this->p === $s) $this->p++;
            }
            $kids[] = $case;
        }
        if (!$this->is('}')) throw new SyntaxFault("Syntax error: expected '}' to close the switch opened at line {$open['line']}", $this->cur()['line'], $this->cur()['col']);
        $this->adv();
        return new Node('Switch', $line, '', [], $kids);
    }

    private function parseTry(): Node
    {
        $line = $this->adv()['line'];
        $res = new Node('Resources', $line);
        if ($this->lang === 'java' && $this->accept('(')) {
            while (!$this->atEof() && !$this->is(')')) {
                $l = $this->cur()['line'];
                if ($this->looksLikeDeclaration() || $this->is('final')) {
                    $ty = $this->tryType(true);
                    $name = $this->isIdent() ? $this->adv()['lexeme'] : $this->failExpected('a resource variable name');
                    $res->children[] = $this->parseDeclarators($ty, $name, $l, 'local');
                } else {
                    $res->children[] = $this->parseExpr();
                }
                if (!$this->accept(';')) break;
            }
            $this->expect(')', 'to close try resources');
        }
        $kids = [$res, $this->parseBlock()];
        $hasHandler = false;
        while ($this->is('catch')) {
            $hasHandler = true;
            $cl = $this->adv()['line'];
            $this->expect('(', "after 'catch'");
            $vt = ''; $vn = '';
            if ($this->is('...')) { $this->adv(); $vt = '...'; }
            else {
                $ty = $this->tryType(true);
                if (!$ty) $this->fail('expected exception type in catch');
                $vt = $ty['text'];
                while ($this->accept('|')) { $t2 = $this->tryType(true); if ($t2) $vt .= '|' . $t2['text']; }
                if ($this->isIdent()) $vn = $this->adv()['lexeme'];
            }
            $this->expect(')', "after catch parameter");
            $kids[] = new Node('Catch', $cl, trim("$vt $vn"), ['varType' => $vt, 'varName' => $vn], [$this->parseBlock()]);
        }
        if ($this->lang === 'java' && $this->accept('finally')) { $hasHandler = true; $kids[] = new Node('Finally', $line, '', [], [$this->parseBlock()]); }
        if (!$hasHandler && $res->children === []) $this->fail("'try' block must be followed by 'catch'" . ($this->lang === 'java' ? " or 'finally'" : ''));
        return new Node('Try', $line, '', [], $kids);
    }

    // ================================================================ expressions
    /** expression with the comma operator (statement level) */
    private function parseExpr(): Node
    {
        $e = $this->parseAssign();
        while ($this->is(',')) {
            $line = $this->adv()['line'];
            $r = $this->parseAssign();
            $e = new Node('Comma', $line, ',', [], [$e, $r]);
        }
        return $e;
    }

    private function parseAssign(): Node
    {
        $left = $this->parseTernary();
        $c = $this->cur();
        if ($c['type'] === 'OPERATOR' && in_array($c['lexeme'], self::ASSIGN_OPS, true)) {
            $this->adv();
            $right = $this->parseAssign();
            return new Node('Assign', $c['line'], $c['lexeme'], ['op' => $c['lexeme']], [$left, $right]);
        }
        return $left;
    }

    private function parseTernary(): Node
    {
        $cond = $this->parseBinary(1);
        if ($this->is('?')) {
            $line = $this->adv()['line'];
            $a = $this->parseExpr();
            $this->expect(':', "in conditional expression '?:'");
            $b = $this->parseAssign();
            return new Node('Ternary', $line, '?:', [], [$cond, $a, $b]);
        }
        return $cond;
    }

    private function parseBinary(int $minPrec): Node
    {
        $left = $this->parseUnary();
        while (true) {
            $c = $this->cur();
            if ($this->lang === 'java' && $this->is('instanceof') && $minPrec <= 7) {
                $this->adv();
                $ty = $this->tryType(true);
                if (!$ty) $this->fail("expected a type after 'instanceof'");
                if ($this->isIdent()) $this->adv();
                $left = new Node('Binary', $c['line'], 'instanceof', ['op' => 'instanceof'],
                    [$left, new Node('TypeRef', $c['line'], $ty['text'], ['typeName' => $ty['text']])]);
                continue;
            }
            if ($c['type'] !== 'OPERATOR' || !isset(self::BIN_PREC[$c['lexeme']])) break;
            $prec = self::BIN_PREC[$c['lexeme']];
            if ($prec < $minPrec) break;
            $this->adv();
            $right = $this->parseBinary($prec + 1);
            $left = new Node('Binary', $c['line'], $c['lexeme'], ['op' => $c['lexeme']], [$left, $right]);
        }
        return $left;
    }

    private function startsOperand(array $k): bool
    {
        if (in_array($k['type'], ['IDENTIFIER', 'INTEGER_CONSTANT', 'FLOAT_CONSTANT', 'STRING', 'CHARACTER', 'BOOLEAN_CONSTANT', 'NULL_CONSTANT'], true)) return true;
        if ($k['type'] === 'KEYWORD' && in_array($k['lexeme'], ['sizeof', 'new', 'this', 'super', 'static_cast', 'dynamic_cast', 'reinterpret_cast', 'const_cast'], true)) return true;
        return in_array($k['lexeme'], ['(', '!', '~'], true) && $k['type'] !== 'STRING';
    }

    private function parseUnary(): Node
    {
        $c = $this->cur(); $line = $c['line'];
        if ($c['type'] === 'OPERATOR' && in_array($c['lexeme'], ['+', '-', '!', '~', '*', '&', '++', '--'], true)) {
            $this->adv();
            $operand = $this->parseUnary();
            return new Node('Unary', $line, $c['lexeme'], ['op' => $c['lexeme'], 'prefix' => true], [$operand]);
        }
        if ($this->is('sizeof')) {
            $this->adv();
            if ($this->is('(')) {
                $save = $this->p; $this->adv();
                $ty = $this->tryType(false);
                if ($ty && $this->is(')')) { $this->adv(); return new Node('Sizeof', $line, $ty['text'], ['typeName' => $ty['text']]); }
                $this->p = $save;
            }
            return new Node('Sizeof', $line, 'expr', [], [$this->parseUnary()]);
        }
        if ($this->is('new')) return $this->parseNew();
        if ($this->lang === 'cpp' && $this->is('delete')) {
            $this->adv();
            $arr = false;
            if ($this->is('[') && $this->is(']', 1)) { $this->adv(); $this->adv(); $arr = true; }
            return new Node('Delete', $line, $arr ? '[]' : '', [], [$this->parseUnary()]);
        }
        if ($this->is('(') && ($cast = $this->tryCast()) !== null) return $cast;
        return $this->parsePostfix($this->parsePrimary());
    }

    private function tryCast(): ?Node
    {
        $save = $this->p; $line = $this->cur()['line'];
        $this->adv(); // (
        $ty = $this->tryType(false);
        if ($ty && $this->is(')')) {
            $next = $this->la(1);
            $builtin = isset($this->typeWords[explode(' ', $ty['base'])[0]]) || $ty['ptr'] > 0;
            $ok = $this->startsOperand($next) || ($builtin && in_array($next['lexeme'], ['-', '+', '*', '&', '++', '--'], true) && $next['type'] === 'OPERATOR');
            if ($ok) {
                $this->adv();
                $operand = $this->parseUnary();
                return new Node('Cast', $line, $ty['text'], ['typeName' => $ty['text']], [$operand]);
            }
        }
        $this->p = $save;
        return null;
    }

    private function parseNew(): Node
    {
        $line = $this->adv()['line'];
        $ty = $this->tryType(true);
        if (!$ty) $this->fail("expected a type after 'new'");
        $kids = []; $isArray = $ty['arr'] > 0;
        if ($this->is('[')) {
            $isArray = true;
            while ($this->is('[')) {
                $this->adv();
                if (!$this->is(']')) $kids[] = $this->parseAssign();
                $this->expect(']', 'to close array size');
            }
            if ($this->is('{')) $kids[] = $this->parseInitList();
        } elseif ($isArray && $this->is('{')) {
            $kids[] = $this->parseInitList();
        } elseif ($this->is('(')) {
            $kids = $this->parseArgs();
            if ($this->lang === 'java' && $this->is('{')) $this->skipBalanced('{', '}'); // anonymous class body
        } elseif ($this->lang === 'cpp' && $this->is('{')) {
            $kids[] = $this->parseInitList();
        } elseif ($this->lang === 'java') {
            $this->failExpected("'(' or '[' after 'new " . $ty['base'] . "'");
        }
        return new Node('New', $line, $ty['text'] . ($isArray ? '[]' : ''), ['typeName' => $ty['base'], 'isArray' => $isArray], $kids);
    }

    private function parseArgs(): array
    {
        $this->expect('(', 'to start argument list');
        $args = [];
        if (!$this->is(')')) {
            do { $args[] = $this->is('{') ? $this->parseInitList() : $this->parseAssign(); } while ($this->accept(','));
        }
        $this->expect(')', 'to close argument list');
        return $args;
    }

    private function parsePostfix(Node $e): Node
    {
        while (true) {
            $c = $this->cur();
            if ($this->is('(')) {
                $args = $this->parseArgs();
                $e = new Node('Call', $c['line'], '', ['argc' => count($args)], array_merge([$e], $args));
            } elseif ($this->is('[')) {
                $this->adv();
                $idx = $this->parseExpr();
                $this->expect(']', 'to close array index');
                $e = new Node('Index', $c['line'], '', [], [$e, $idx]);
            } elseif ($this->is('.') || $this->is('->')) {
                $op = $this->adv()['lexeme'];
                $n = $this->cur();
                if ($n['type'] === 'IDENTIFIER' || $n['type'] === 'KEYWORD') $this->adv();
                else $this->failExpected("a member name after '$op'");
                $e = new Node('Member', $c['line'], $op . $n['lexeme'], ['op' => $op, 'name' => $n['lexeme']], [$e]);
            } elseif ($this->is('++') || $this->is('--')) {
                $this->adv();
                $e = new Node('Postfix', $c['line'], $c['lexeme'], ['op' => $c['lexeme']], [$e]);
            } else {
                break;
            }
        }
        return $e;
    }

    private function parsePrimary(): Node
    {
        $c = $this->cur(); $line = $c['line'];
        switch ($c['type']) {
            case 'INTEGER_CONSTANT': $this->adv(); return new Node('Literal', $line, $c['lexeme'] . ' (int)', ['kind' => 'int', 'value' => $c['lexeme']]);
            case 'FLOAT_CONSTANT':
                $this->adv();
                $kind = preg_match('/[fF]$/', $c['lexeme']) && !preg_match('/^0[xX]/', $c['lexeme']) ? 'float' : 'double';
                return new Node('Literal', $line, $c['lexeme'] . " ($kind)", ['kind' => $kind, 'value' => $c['lexeme']]);
            case 'STRING': $this->adv(); return new Node('Literal', $line, $this->shorten($c['lexeme']) . ' (string)', ['kind' => 'string', 'value' => $c['lexeme']]);
            case 'CHARACTER': $this->adv(); return new Node('Literal', $line, $c['lexeme'] . ' (char)', ['kind' => 'char', 'value' => $c['lexeme']]);
            case 'BOOLEAN_CONSTANT': $this->adv(); return new Node('Literal', $line, $c['lexeme'] . ' (bool)', ['kind' => 'bool', 'value' => $c['lexeme']]);
            case 'NULL_CONSTANT': $this->adv(); return new Node('Literal', $line, $c['lexeme'] . ' (null)', ['kind' => 'null', 'value' => $c['lexeme']]);
            case 'IDENTIFIER': {
                $name = $this->adv()['lexeme'];
                $qualified = false;
                while ($this->lang === 'cpp' && $this->is('::') && ($this->isIdent(1) || $this->is('~', 1))) {
                    $this->adv(); $name .= '::' . $this->adv()['lexeme']; $qualified = true;
                }
                if ($this->lang === 'cpp' && $this->is('<')) { // vector<int>(3, 0), max<int>(a, b)
                    $parts = explode('::', $name);
                    if (isset($this->known[end($parts)])) {
                        $save = $this->p;
                        $targs = $this->scanTypeArgs();
                        if ($targs !== null && ($this->is('(') || $this->is('{'))) $name .= $targs;
                        else $this->p = $save;
                    }
                }
                return new Node('Ident', $line, $name, ['name' => $name, 'qualified' => $qualified]);
            }
        }
        if ($c['type'] === 'KEYWORD') {
            $lx = $c['lexeme'];
            if ($lx === 'this' || $lx === 'super') { $this->adv(); return new Node('Ident', $line, $lx, ['name' => $lx, 'qualified' => false, 'keyword' => true]); }
            if (in_array($lx, ['static_cast', 'dynamic_cast', 'reinterpret_cast', 'const_cast'], true)) {
                $this->adv();
                $this->expect('<', "after $lx");
                $ty = $this->tryType(true);
                if (!$ty) $this->fail("expected a type in $lx<...>");
                $this->expect('>', "to close $lx<...>");
                $this->expect('(', "after $lx<...>");
                $e = $this->parseExpr();
                $this->expect(')', "to close $lx");
                return new Node('Cast', $line, $ty['text'], ['typeName' => $ty['text']], [$e]);
            }
            if (isset($this->typeWords[$lx]) && $this->is('(', 1)) { // functional cast: int(x), double(y)
                $this->adv(); $this->adv();
                $e = $this->parseExpr();
                $this->expect(')', "to close $lx(...)");
                return new Node('Cast', $line, $lx, ['typeName' => $lx], [$e]);
            }
        }
        if ($this->is('(')) {
            $this->adv();
            $e = $this->parseExpr();
            $this->expect(')', "to close '(' opened at line $line");
            return $e;
        }
        if ($this->is('{')) return $this->parseInitList();
        if ($c['type'] === 'EOF') $this->fail('unexpected end of file - expected an expression');
        $this->fail("expected an expression but found '" . $this->shorten($c['lexeme']) . "'");
    }
}
