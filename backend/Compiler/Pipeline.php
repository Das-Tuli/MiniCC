<?php
require_once __DIR__ . '/Lexer.php';
require_once __DIR__ . '/Parser.php';
require_once __DIR__ . '/SemanticAnalyzer.php';
require_once __DIR__ . '/IntermediateCodeGenerator.php';

/**
 * Pipeline - runs the front-end phases in order and gathers their results.
 *
 *   source -> Lexer -> Parser(AST) -> SemanticAnalyzer -> IntermediateCodeGenerator
 *
 * A phase only runs when the previous ones produced no errors that would make its output
 * meaningless (e.g. semantic analysis of a half-parsed tree would only produce noise).
 */
class Pipeline
{
    public const MAX_TOKENS = 30000;

    public static function analyze(string $language, string $source): array
    {
        $result = ['language' => $language];
        $t0 = microtime(true);

        // ---- 1. lexical analysis
        $lexer = new Lexer($language);
        $lex = $lexer->tokenize($source);
        $lexErrors = array_values(array_filter($lex['errors'], fn($e) => $e['severity'] === 'error'));
        if (count($lex['tokens']) > self::MAX_TOKENS) {
            return ['language' => $language, 'fatal' => 'Program too large for front-end analysis (more than ' . self::MAX_TOKENS . ' tokens).'];
        }
        $result['lexical'] = [
            'status' => $lexErrors ? 'errors' : 'ok',
            'tokens' => $lex['tokens'], 'symbols' => $lex['symbols'], 'errors' => $lex['errors'], 'stats' => $lex['stats'],
            'lines' => substr_count(str_replace("\r\n", "\n", $source), "\n") + 1,
        ];

        // ---- 2. syntax analysis
        $parser = new Parser($language);
        $parse = $parser->parse($lex['tokens']);
        $syntaxErrors = $parse['errors'];
        $result['syntax'] = [
            'status' => $syntaxErrors ? 'errors' : 'ok',
            'errors' => $syntaxErrors,
            'nodes' => $parse['ast']->count(),
            'tree' => $syntaxErrors ? null : $parse['ast']->toArray(),
            'partialTree' => $syntaxErrors ? $parse['ast']->toArray() : null,
            'text' => $syntaxErrors ? null : $parse['ast']->toText(),
        ];

        // ---- 3. semantic analysis
        if ($lexErrors || $syntaxErrors) {
            $result['semantic'] = ['status' => 'skipped', 'reason' => 'Skipped: fix the lexical/syntax errors first.', 'diagnostics' => [], 'symbols' => []];
            $result['intermediate'] = ['status' => 'skipped', 'reason' => 'Skipped: fix the lexical/syntax errors first.', 'instructions' => [], 'text' => ''];
        } else {
            $sem = (new SemanticAnalyzer($language))->analyze($parse['ast']);
            $semErrors = array_filter($sem['diagnostics'], fn($d) => $d['severity'] === 'error');
            $result['semantic'] = ['status' => $semErrors ? 'errors' : 'ok', 'diagnostics' => $sem['diagnostics'], 'symbols' => $sem['symbols']];

            // ---- 4. intermediate code (generated even when semantic errors exist; the tree is well-formed)
            $ir = (new IntermediateCodeGenerator())->generate($parse['ast']);
            $result['intermediate'] = ['status' => 'ok', 'instructions' => $ir['instructions'], 'text' => $ir['text'], 'stats' => $ir['stats'],
                'note' => $semErrors ? 'Generated although semantic errors were reported.' : null];
        }
        $result['frontendMs'] = (int)round((microtime(true) - $t0) * 1000);
        return $result;
    }

    /** One flat, sorted list of every front-end diagnostic (for the error panel). */
    public static function diagnostics(array $a): array
    {
        $out = [];
        foreach ($a['lexical']['errors'] ?? [] as $e) $out[] = ['phase' => 'lexical', 'severity' => $e['severity'], 'line' => $e['line'], 'col' => $e['col'], 'message' => $e['message']];
        foreach ($a['syntax']['errors'] ?? [] as $e) $out[] = ['phase' => 'syntax', 'severity' => $e['severity'], 'line' => $e['line'], 'col' => $e['col'], 'message' => $e['message']];
        foreach ($a['semantic']['diagnostics'] ?? [] as $d) $out[] = ['phase' => 'semantic', 'severity' => $d['severity'], 'line' => $d['line'], 'col' => null, 'message' => $d['message']];
        usort($out, fn($x, $y) => [$x['line'], $x['col'] ?? 0] <=> [$y['line'], $y['col'] ?? 0]);
        return $out;
    }
}
