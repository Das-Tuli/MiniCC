<?php
require_once __DIR__ . '/LanguageProfile.php';
require_once __DIR__ . '/Node.php';
require_once __DIR__ . '/SymbolTable.php';

/**
 * SemanticAnalyzer - Phase 3.
 *
 * Walks the AST and enforces rules the grammar cannot express:
 *   - declarations: undeclared identifiers, duplicate declarations, scope violations
 *   - types: assignment / initialisation / argument / return compatibility, invalid operands
 *   - functions: undeclared calls, argument count and type checks, return rules, main()
 *   - flow: break/continue outside loops, assignment to const/final, constant division by zero
 *
 * It is deliberately conservative: when a type cannot be determined (library classes, templates,
 * generics) it is treated as 'unknown' and no diagnostic is produced.
 */
class SemanticAnalyzer
{
    private string $lang;
    private array $profile;
    private SymbolTable $st;
    private array $diags = [];
    private array $seen = [];
    private array $classes = [];       // name => [kind, bases, fields, methods, line]
    private array $functions = [];     // global functions: name => [sig...]
    private array $declaredFns = [];   // function names whose declaration has been passed (C/C++ ordering)
    private array $macros = [];
    private array $opaque = [];        // typedef names with unknown structure
    private array $definedFns = [];    // function definitions seen so far (duplicate detection)
    private array $library;
    private array $classStack = [];
    private ?array $curFn = null;
    private int $loopDepth = 0;
    private int $switchDepth = 0;
    private bool $isJava;
    private bool $isC;

    private const INT_RANK = ['byte' => 1, 'char' => 2, 'short' => 2, 'int' => 3, 'long' => 4, 'float' => 5, 'double' => 6];

    public function __construct(string $language)
    {
        $this->lang = $language;
        $this->isJava = $language === 'java';
        $this->isC = $language === 'c';
        $this->profile = LanguageProfile::get($language);
        $this->library = array_flip($this->profile['library']);
    }

    public function analyze(Node $program): array
    {
        $this->st = new SymbolTable();
        $this->diags = []; $this->seen = [];
        $this->classes = []; $this->functions = []; $this->declaredFns = []; $this->macros = []; $this->opaque = []; $this->definedFns = [];
        $this->classStack = []; $this->curFn = null;

        $this->collect($program->children, null);
        $this->visitItems($program->children);
        $this->checkMain();

        usort($this->diags, fn($a, $b) => [$a['line'], $a['col'] ?? 0] <=> [$b['line'], $b['col'] ?? 0]);
        return ['diagnostics' => $this->diags, 'symbols' => $this->st->rows()];
    }

    // ------------------------------------------------------------ diagnostics
    private function report(string $sev, string $cat, int $line, string $msg): void
    {
        $key = "$sev|$line|$msg";
        if (isset($this->seen[$key])) return;
        $this->seen[$key] = true;
        $this->diags[] = ['severity' => $sev, 'category' => $cat, 'line' => $line, 'message' => $msg];
    }
    private function err(string $cat, int $line, string $msg): void { $this->report('error', $cat, $line, $msg); }
    private function warn(string $cat, int $line, string $msg): void { $this->report('warning', $cat, $line, $msg); }

    // ----------------------------------------------------------- pre-pass (hoisting)
    private function sigOf(Node $f): array
    {
        $params = $f->attr('params', []);
        $min = 0; $variadic = false;
        foreach ($params as $p) { if (!empty($p['variadic'])) $variadic = true; elseif (empty($p['default'])) $min++; }
        return ['name' => $f->attr('name'), 'ret' => $f->attr('retType', 'void'), 'params' => $params, 'min' => $min,
                'max' => $variadic ? PHP_INT_MAX : count($params), 'line' => $f->line, 'proto' => $f->attr('proto', true), 'ctor' => $f->attr('isCtor', false)];
    }

    private function collect(array $items, ?string $cls): void
    {
        foreach ($items as $n) {
            switch ($n->type) {
                case 'Namespace': case 'LinkageBlock': case 'Group':
                    $this->collect($n->children, $cls);
                    break;
                case 'Preprocessor':
                    if (preg_match('/^#\s*define\s+([A-Za-z_]\w*)(\()?/', $n->attr('text', $n->detail), $m)) $this->macros[$m[1]] = !empty($m[2]);
                    break;
                case 'Typedef':
                    $this->opaque[$n->attr('name')] = true;
                    if ($n->children && $n->children[0]->type === 'ClassDecl') {
                        $this->registerClass($n->children[0], $n->attr('name'));
                    }
                    break;
                case 'ClassDecl':
                    $this->registerClass($n, null);
                    break;
                case 'FunctionDecl':
                    $name = $n->attr('name');
                    if (strpos($name, '::') !== false) {
                        $p = explode('::', $name); $m = array_pop($p); $c = array_pop($p);
                        if (isset($this->classes[$c])) { $this->classes[$c]['methods'][$m][] = $this->sigOf($n); break; }
                    }
                    $this->functions[$name][] = $this->sigOf($n);
                    break;
            }
        }
    }

    private function registerClass(Node $n, ?string $alias): void
    {
        $name = $alias ?? $n->attr('name');
        if ($name === '' || $name === null) return;
        if (!isset($this->classes[$name]) || $n->attr('forward') !== true) {
            if (isset($this->classes[$name]) && $n->attr('forward') === true) return;
            $this->classes[$name] = ['kind' => $n->attr('kind'), 'bases' => $n->attr('bases', []), 'fields' => [], 'methods' => [],
                'line' => $n->line, 'enumerators' => $n->attr('enumerators', [])];
        }
        foreach ($n->children as $m) {
            if ($m->type === 'VarDecl') {
                foreach ($m->children as $d) {
                    $this->classes[$name]['fields'][$d->attr('name')] = [
                        'type' => $this->declType($m, $d), 'line' => $d->line, 'const' => $m->attr('const', false)];
                }
            } elseif ($m->type === 'FunctionDecl') {
                $this->classes[$name]['methods'][$m->attr('name')][] = $this->sigOf($m);
            } elseif ($m->type === 'ClassDecl') {
                $this->registerClass($m, null);
            } elseif ($m->type === 'Group') {
                $this->registerClass($m->children[0], null);
            }
        }
    }

    // ------------------------------------------------------------------ types
    private function declType(Node $vd, Node $d): string
    {
        $t = $vd->attr('typeName');
        $base = $vd->attr('base');
        $extraPtr = $d->attr('ptr', 0) - 0;
        // typeName already includes the pointer stars attached to the first declarator
        $t = preg_replace('/\*+$/', '', preg_replace('/(\[\])+$/', '', $t));
        $t = trim(str_replace(['const ', 'static '], '', $t));
        $t .= str_repeat('*', $d->attr('ptr', 0));
        $declaredArr = substr_count($vd->attr('typeName'), '[]');
        $dims = $d->attr('dims', 0);
        $t .= str_repeat('[]', max($dims, $declaredArr));
        return $t;
    }

    private function normalize(string $t): string
    {
        $t = trim(preg_replace('/\b(const|final|static|volatile|register|extern|constexpr|mutable)\b/', '', $t));
        $t = preg_replace('/^(struct|class|union|enum)\s+/', '', $t);
        $t = preg_replace('/^std::/', '', $t);
        $t = preg_replace('/\s+/', ' ', $t);
        return trim($t);
    }

    private function kind(string $t): string
    {
        $t = $this->normalize($t);
        if ($t === '' || $t === 'auto' || $t === 'var' || $t === 'unknown') return 'unknown';
        if ($t === 'null') return 'null';
        if (substr($t, -2) === '[]') return 'array';
        if (substr($t, -1) === '*') return 'ptr';
        if (strpos($t, '<') !== false) return 'unknown';
        $b = preg_replace('/^(unsigned|signed) ?/', '', $t);
        if ($b === '') $b = 'int';
        if (in_array($b, ['char', 'short', 'int', 'long', 'long int', 'long long', 'short int', 'byte', 'wchar_t', 'size_t', 'Integer', 'Long', 'Short', 'Byte', 'Character',
            'int8_t', 'int16_t', 'int32_t', 'int64_t', 'uint8_t', 'uint16_t', 'uint32_t', 'uint64_t', 'long long int', 'ptrdiff_t', 'time_t'], true)) return 'int';
        if (in_array($b, ['float', 'double', 'long double', 'Double', 'Float'], true)) return 'float';
        if (in_array($b, ['bool', 'boolean', 'Boolean', '_Bool'], true)) return 'bool';
        if (in_array($b, ['string', 'String'], true)) return 'string';
        if ($b === 'void') return 'void';
        if (isset($this->opaque[$b]) && !isset($this->classes[$b])) return 'unknown';
        if (isset($this->classes[$b])) return $this->classes[$b]['kind'] === 'enum' && !$this->isJava ? 'int' : 'class';
        return 'unknown';
    }

    private function rank(string $t): int
    {
        $b = preg_replace('/^(unsigned|signed) ?/', '', $this->normalize($t));
        $map = ['char' => 'char', 'Character' => 'char', 'short' => 'short', 'Short' => 'short', 'byte' => 'byte', 'Byte' => 'byte',
                'long' => 'long', 'Long' => 'long', 'long long' => 'long', 'long int' => 'long', 'long long int' => 'long', 'size_t' => 'long',
                'int64_t' => 'long', 'uint64_t' => 'long', 'float' => 'float', 'Float' => 'float', 'double' => 'double', 'Double' => 'double', 'long double' => 'double'];
        return self::INT_RANK[$map[$b] ?? 'int'] ?? 3;
    }

    private function pretty(string $t): string
    {
        $t = $this->normalize($t);
        if ($this->isJava && $t === 'string') return 'String';
        return $t;
    }

    private function elementOf(string $t): string
    {
        $t = $this->normalize($t);
        if (substr($t, -2) === '[]') return substr($t, 0, -2);
        if (substr($t, -1) === '*') return substr($t, 0, -1);
        return 'unknown';
    }

    private function isConstInt(Node $n): bool
    {
        if ($n->type === 'Literal') return in_array($n->attr('kind'), ['int', 'char'], true) && !preg_match('/[lL]$/', (string)$n->attr('value'));
        if ($n->type === 'Unary') return $this->isConstInt($n->children[0]);
        if ($n->type === 'Binary') return $this->isConstInt($n->children[0]) && $this->isConstInt($n->children[1]);
        if ($n->type === 'Cast') return false;
        return false;
    }

    private function isNullLiteral(Node $n): bool
    {
        return $n->type === 'Literal' && ($n->attr('kind') === 'null' || ($n->attr('kind') === 'int' && $n->attr('value') === '0'));
    }

    /** @return array|null [severity, message] */
    private function assignProblem(string $target, string $value, ?Node $valueNode, string $ctx): ?array
    {
        $tk = $this->kind($target); $vk = $this->kind($value);
        if ($tk === 'unknown' || $vk === 'unknown' || $tk === 'void' && $ctx !== 'init') return null;
        $T = $this->pretty($target); $V = $this->pretty($value);
        if ($vk === 'void') return ['error', "cannot use a void expression as a value (it is converted to '$T')"];
        $java = $this->isJava; $c = $this->isC;
        $incompatible = $java ? "incompatible types: $V cannot be converted to $T" : "cannot convert '$V' to '$T'";

        switch ($tk) {
            case 'int':
            case 'float':
                if ($vk === 'string') return [$c ? 'warning' : 'error', $c ? "$ctx makes integer from pointer ('$V' to '$T') without a cast" : $incompatible];
                if ($vk === 'ptr' || $vk === 'array') return [$java || !$c ? 'error' : 'warning', $c ? "$ctx makes integer from pointer ('$V' to '$T') without a cast" : $incompatible];
                if ($vk === 'class') return ['error', $incompatible];
                if ($vk === 'null') return $java ? ['error', $incompatible] : null;
                if ($vk === 'bool') return $java ? ['error', $incompatible] : null;
                if ($vk === 'int' || $vk === 'float') {
                    $tr = $this->rank($target); $vr = $this->rank($value);
                    if ($java) {
                        if ($vr > $tr) {
                            if ($valueNode && $this->isConstInt($valueNode) && $tr <= 3) return null;
                            return ['error', "incompatible types: possible lossy conversion from $V to $T"];
                        }
                        if ($tk === 'int' && $vk === 'int' && $tr < 3 && $tr < $vr) return ['error', "incompatible types: possible lossy conversion from $V to $T"];
                    } elseif ($tk === 'int' && $vk === 'float') {
                        return ['warning', "implicit conversion from '$V' to '$T' loses the fractional part"];
                    }
                }
                return null;
            case 'bool':
                if ($java && $vk !== 'bool') return ['error', $incompatible];
                if ($vk === 'class' || $vk === 'string' && !$c && !$java) return ['error', $incompatible];
                return null;
            case 'string':
                if ($vk === 'string' || $vk === 'null') return null;
                if ($vk === 'ptr' && !$java) return null;
                return ['error', $incompatible];
            case 'ptr':
                if ($java) return null;
                if ($vk === 'null' || $vk === 'array' || $vk === 'ptr') {
                    if ($vk === 'ptr' && $this->normalize($target) !== $this->normalize($value) && !in_array('void*', [$this->normalize($target), $this->normalize($value)], true)
                        && !($valueNode && $valueNode->type === 'Cast')) {
                        $te = $this->elementOf($target); $ve = $this->elementOf($value);
                        $related = $this->kind($te) === 'class' && $this->kind($ve) === 'class' && ($this->derivesFrom($this->normalize($ve), $this->normalize($te)) || $this->derivesFrom($this->normalize($te), $this->normalize($ve)));
                        if (!$related && $this->kind($te) !== 'unknown' && $this->kind($ve) !== 'unknown' && $te !== $ve && !($this->kind($te) === 'int' && $this->kind($ve) === 'int' && $this->rank($te) === $this->rank($ve))) {
                            return ['warning', "incompatible pointer types: '$V' assigned to '$T'"];
                        }
                    }
                    return null;
                }
                if ($vk === 'string') return $this->normalize($target) === 'char*' || $this->normalize($target) === 'void*' ? null : ['warning', "incompatible pointer types: '$V' assigned to '$T'"];
                if ($vk === 'int' && $valueNode && $this->isNullLiteral($valueNode)) return null;
                if ($vk === 'int') return [$c ? 'warning' : 'error', $c ? "$ctx makes pointer from integer ('$V' to '$T') without a cast" : $incompatible];
                return ['error', $incompatible];
            case 'array':
                if ($vk === 'array' || $vk === 'null' || $vk === 'ptr' || $vk === 'string' && !$java) return null;
                return ['error', $incompatible];
            case 'class':
                if ($vk === 'class') {
                    $a = $this->normalize($target); $b = $this->normalize($value);
                    if ($a === $b || $this->derivesFrom($b, $a) || $this->derivesFrom($a, $b)) return null;
                    return ['error', $incompatible];
                }
                if ($vk === 'null') return $java ? null : ['error', $incompatible];
                return $this->lang === 'cpp' && $vk !== 'string' ? ['warning', "$ctx converts '$V' to class type '$T' (needs a matching constructor)"] : ['error', $incompatible];
        }
        return null;
    }

    private function derivesFrom(string $cls, string $base, int $depth = 0): bool
    {
        if ($depth > 10 || !isset($this->classes[$cls])) return false;
        foreach ($this->classes[$cls]['bases'] as $b) {
            $b = $this->normalize($b);
            if ($b === $base || $this->derivesFrom($b, $base, $depth + 1)) return true;
        }
        return false;
    }

    private function classHasUnknownBase(string $cls, int $depth = 0): bool
    {
        if ($depth > 10 || !isset($this->classes[$cls])) return true;
        foreach ($this->classes[$cls]['bases'] as $b) {
            $b = $this->normalize(preg_replace('/<.*>/', '', $b));
            if (!isset($this->classes[$b]) || $this->classHasUnknownBase($b, $depth + 1)) return true;
        }
        return false;
    }

    private function findField(string $cls, string $name, int $depth = 0): ?array
    {
        if ($depth > 10 || !isset($this->classes[$cls])) return null;
        $c = $this->classes[$cls];
        if (isset($c['fields'][$name])) return $c['fields'][$name];
        if (in_array($name, $c['enumerators'] ?? [], true)) return ['type' => $cls, 'line' => $c['line'], 'const' => true];
        foreach ($c['bases'] as $b) { $r = $this->findField($this->normalize($b), $name, $depth + 1); if ($r) return $r; }
        return null;
    }

    private function findMethods(string $cls, string $name, int $depth = 0): array
    {
        if ($depth > 10 || !isset($this->classes[$cls])) return [];
        $c = $this->classes[$cls];
        $r = $c['methods'][$name] ?? [];
        foreach ($c['bases'] as $b) $r = array_merge($r, $this->findMethods($this->normalize($b), $name, $depth + 1));
        return $r;
    }

    // ----------------------------------------------------------------- walkers
    private function visitItems(array $items): void
    {
        foreach ($items as $n) $this->visitItem($n);
    }

    private function visitItem(Node $n): void
    {
        switch ($n->type) {
            case 'Namespace': case 'LinkageBlock': case 'Group': $this->visitItems($n->children); break;
            case 'Preprocessor':
                if (preg_match('/^#\s*define\s+([A-Za-z_]\w*)/', $n->attr('text', $n->detail), $m)) $this->st->declare($m[1], 'macro', 'macro', $n->line);
                break;
            case 'Typedef':
                if ($n->children) $this->visitItem($n->children[0]);
                break;
            case 'ClassDecl': $this->visitClass($n); break;
            case 'FunctionDecl': $this->visitFunction($n); break;
            case 'VarDecl': $this->visitVarDecl($n); break;
            case 'Block': $this->visitStmt($n); break; // Java initializer block
        }
    }

    private function visitClass(Node $c): void
    {
        $name = $c->attr('name');
        $label = ($c->attr('kind') ?? 'class') . ' ' . $name;
        if ($name !== '' && $c->attr('forward') !== true) {
            $prev = $this->st->declare($name, $c->attr('kind'), 'class', $c->line);
            if ($prev && $prev['kind'] === 'class' && $this->classes[$name]['line'] !== $c->line) {
                $this->err('redeclaration', $c->line, "Redefinition of $label (first defined at line {$prev['line']})");
            }
        }
        // C / C++ enumerators live in the enclosing scope (Java enum constants are reached as Type.CONSTANT)
        if (!$this->isJava) {
            foreach ($c->attr('enumerators', []) as $e) {
                $prev = $this->st->declare($e, $name !== '' ? $name : 'int', 'enumerator', $c->line, ['const' => true]);
                if ($prev) $this->err('redeclaration', $c->line, "Enumerator '$e' redeclared (previously declared at line {$prev['line']})");
            }
        }
        $this->classStack[] = $name;
        $this->st->enter($label, 'class', $c->line);
        if ($this->isJava) foreach ($c->attr('enumerators', []) as $e) $this->st->declare($e, $name, 'enumerator', $c->line, ['const' => true]);
        // declare all fields first so methods can see them regardless of order
        foreach ($c->children as $m) {
            if ($m->type !== 'VarDecl') continue;
            foreach ($m->children as $d) {
                $prev = $this->st->declare($d->attr('name'), $this->declType($m, $d), 'field', $d->line, ['const' => $m->attr('const', false)]);
                if ($prev) $this->err('redeclaration', $d->line, "Duplicate member '{$d->attr('name')}' in $label (previously declared at line {$prev['line']})");
            }
        }
        $seenSigs = [];
        foreach ($c->children as $m) {
            if ($m->type === 'VarDecl') { $this->visitVarInits($m); continue; }
            if ($m->type === 'FunctionDecl') {
                $sig = $m->attr('name') . '(' . implode(',', array_map(fn($p) => $this->normalize($p['type']), $m->attr('params', []))) . ')';
                if (!$m->attr('proto') && isset($seenSigs[$sig])) $this->err('redeclaration', $m->line, "Duplicate definition of method '$sig' in $label");
                if (!$m->attr('proto')) $seenSigs[$sig] = true;
            }
            $this->visitItem($m);
        }
        $this->st->exit();
        array_pop($this->classStack);
    }

    private function visitFunction(Node $f): void
    {
        $name = $f->attr('name'); $params = $f->attr('params', []);
        $cls = $f->attr('cls');
        if (strpos($name, '::') !== false) { $p = explode('::', $name); array_pop($p); $cls = array_pop($p); }
        $inClass = !empty($this->classStack);
        $isProto = $f->attr('proto', true);

        if (!$inClass && $cls === null) {
            // global function: duplicate definition check (C forbids overloads; C++ allows differing signatures)
            $sigText = implode(',', array_map(fn($p) => $this->normalize($p['type']), $params));
            $key = $this->lang . '|' . $name . ($this->isC ? '' : "($sigText)");
            if (!$isProto) {
                if (isset($this->definedFns[$key])) {
                    $this->err('redeclaration', $f->line, "Redefinition of function '$name' (first defined at line {$this->definedFns[$key]})");
                }
                $this->definedFns[$key] = $f->line;
            }
            $existing = $this->st->lookup($name);
            if ($existing && $existing['kind'] !== 'function' && $existing['scope'] === 'global') {
                $this->err('redeclaration', $f->line, "'$name' redeclared as a different kind of symbol (previously declared at line {$existing['line']})");
            } elseif (!$existing) {
                $this->st->declare($name, $f->attr('retType'), 'function', $f->line, ['allowRedeclare' => true]);
            }
            $this->declaredFns[$name] = true;
        } elseif ($cls !== null && !$inClass) {
            $this->classStack[] = $cls; // out-of-class method definition: members of $cls are visible
        }
        if ($isProto) { if ($cls !== null && !$inClass) array_pop($this->classStack); return; }

        $saved = [$this->curFn, $this->loopDepth, $this->switchDepth];
        $this->curFn = ['name' => $name, 'ret' => $f->attr('retType', 'void'), 'ctor' => $f->attr('isCtor', false), 'returns' => 0, 'line' => $f->line];
        $this->loopDepth = 0; $this->switchDepth = 0;
        $this->st->enter(($f->attr('isCtor') ? 'constructor ' : 'function ') . $name, 'function', $f->line);
        if ($cls !== null && !$inClass && isset($this->classes[$cls])) {
            foreach ($this->classes[$cls]['fields'] as $fn => $fi) $this->st->declare($fn, $fi['type'], 'field', $fi['line'], ['const' => $fi['const']]);
        }
        foreach ($params as $p) {
            if ($p['name'] === '' || $p['name'] === '(fnptr)') continue;
            $prev = $this->st->declare($p['name'], $this->normalize($p['type']), 'parameter', $p['line'] ?? $f->line, ['const' => !empty($p['const']) && $this->isJava]);
            if ($prev) $this->err('redeclaration', $p['line'] ?? $f->line, "Duplicate parameter '{$p['name']}' in function '$name' (first at line {$prev['line']})");
            if ($this->kind($p['type']) === 'void' ) $this->err('type', $f->line, "Parameter '{$p['name']}' has type void");
        }
        $body = $f->children[0] ?? null;
        if ($body) {
            foreach ($body->children as $s) $this->visitStmt($s);
            if (!$this->curFn['ctor'] && $this->kind($this->curFn['ret']) !== 'void' && $this->curFn['returns'] === 0
                && $name !== 'main' && $this->curFn['ret'] !== 'void') {
                $this->warn('function', $f->line, "Function '$name' has return type '{$this->pretty($this->curFn['ret'])}' but contains no return statement");
            }
        }
        $this->st->exit();
        [$this->curFn, $this->loopDepth, $this->switchDepth] = $saved;
        if ($cls !== null && !$inClass) array_pop($this->classStack);
    }

    private function visitVarDecl(Node $vd): void
    {
        $isField = false;
        $tn = $this->normalize($vd->attr('typeName'));
        foreach ($vd->children as $d) {
            $name = $d->attr('name');
            $type = $this->declType($vd, $d);
            $kids = $d->children;
            $init = null;
            if ($d->attr('hasInit')) $init = end($kids);
            // array dimension expressions
            $nDims = count($kids) - ($init ? 1 : 0);
            for ($i = 0; $i < $nDims; $i++) {
                $dt = $this->exprType($kids[$i]);
                if (in_array($this->kind($dt), ['float', 'string', 'class'], true)) $this->err('type', $d->line, "Size of array '$name' has non-integer type '{$this->pretty($dt)}'");
            }
            // auto / var inference
            if (in_array($tn, ['auto', 'var'], true) && $init && $init->type !== 'InitList') $type = $this->exprType($init);
            if ($this->kind($type) === 'void' && $d->attr('ptr') === 0) $this->err('type', $d->line, "Variable '$name' declared with type void");

            // duplicates
            $prev = $this->isJava ? $this->st->lookupLocal($name) : null;
            $inFnScope = $this->curFn !== null;
            if ($this->isJava && $inFnScope && $prev && in_array($prev['kind'], ['variable', 'parameter'], true)) {
                $this->err('redeclaration', $d->line, "Variable '$name' is already defined in this method (declared at line {$prev['line']})");
            } else {
                $prev = $this->st->declare($name, $type, $inFnScope ? 'variable' : 'variable', $d->line, ['const' => $vd->attr('const', false)]);
                if ($prev) {
                    $what = in_array($prev['kind'], ['function'], true) ? "'$name' redeclared as a different kind of symbol" : "Redeclaration of '$name' in the same scope";
                    $this->err('redeclaration', $d->line, "$what (previously declared at line {$prev['line']})");
                }
            }
            if ($init) $this->checkInit($type, $init, $d->line, $name);
        }
    }

    /** Only the initializers (fields were already declared by visitClass). */
    private function visitVarInits(Node $vd): void
    {
        foreach ($vd->children as $d) {
            $type = $this->declType($vd, $d);
            if ($d->attr('hasInit')) { $kids = $d->children; $this->checkInit($type, end($kids), $d->line, $d->attr('name')); }
        }
    }

    private function checkInit(string $type, Node $init, int $line, string $name): void
    {
        if ($init->type === 'InitList') {
            foreach ($init->children as $e) {
                if ($e->type === 'InitList') { foreach ($e->children as $x) $this->exprType($x); continue; }
                $et = $this->exprType($e);
                if ($this->kind($type) === 'array') {
                    $pr = $this->assignProblem($this->elementOf($type), $et, $e, 'initialization');
                    if ($pr) $this->report($pr[0], 'type', $line, "Initializer element for '$name': " . $pr[1]);
                }
            }
            return;
        }
        if ($init->type === 'CtorArgs') { foreach ($init->children as $a) $this->exprType($a); return; }
        $vt = $this->exprType($init);
        if ($this->kind($type) === 'array' && $this->kind($vt) === 'string' && $this->normalize($type) === 'char[]') return; // char s[] = "text"
        $pr = $this->assignProblem($type, $vt, $init, 'initialization');
        if ($pr) $this->report($pr[0], 'type', $line, "Type mismatch initializing '$name': " . $pr[1]);
    }

    private function visitStmt(Node $n): void
    {
        switch ($n->type) {
            case 'Block':
                $this->st->enter("block (line {$n->line})", 'block', $n->line);
                foreach ($n->children as $s) $this->visitStmt($s);
                $this->st->exit();
                break;
            case 'VarDecl': $this->visitVarDecl($n); break;
            case 'ExprStmt': $this->exprType($n->children[0]); break;
            case 'If':
                $this->checkCondition($n->children[0], 'if');
                $this->visitScoped($n->children[1]);
                if (isset($n->children[2])) $this->visitScoped($n->children[2]);
                break;
            case 'While':
                $this->checkCondition($n->children[0], 'while');
                $this->loopDepth++; $this->visitScoped($n->children[1]); $this->loopDepth--;
                break;
            case 'DoWhile':
                $this->loopDepth++; $this->visitScoped($n->children[0]); $this->loopDepth--;
                $this->checkCondition($n->children[1], 'do-while');
                break;
            case 'For':
                $this->st->enter("for (line {$n->line})", 'block', $n->line);
                [$i, $c, $u, $b] = $n->children;
                if ($i->type !== 'Empty') $this->visitStmt($i);
                if ($c->type !== 'Empty') $this->checkCondition($c, 'for');
                if ($u->type !== 'Empty') $this->exprType($u);
                $this->loopDepth++; $this->visitScoped($b); $this->loopDepth--;
                $this->st->exit();
                break;
            case 'ForEach':
                $it = $this->exprType($n->children[0]);
                $this->st->enter("for-each (line {$n->line})", 'block', $n->line);
                $vt = $n->attr('varType');
                if (in_array($this->normalize($vt), ['auto', 'var', 'auto&', 'const auto'], true) || $this->kind($vt) === 'unknown' && strpos($vt, 'auto') !== false) $vt = $this->elementOf($it);
                $prev = $this->isJava ? $this->st->lookupLocal($n->attr('varName')) : null;
                if ($prev && in_array($prev['kind'], ['variable', 'parameter'], true)) {
                    $this->err('redeclaration', $n->line, "Variable '{$n->attr('varName')}' is already defined in this method (declared at line {$prev['line']})");
                } else {
                    $this->st->declare($n->attr('varName'), $vt, 'variable', $n->line);
                }
                $this->loopDepth++; $this->visitScoped($n->children[1]); $this->loopDepth--;
                $this->st->exit();
                break;
            case 'Switch':
                $st = $this->exprType($n->children[0]);
                if (in_array($this->kind($st), ['float', 'bool'], true) && $this->lang !== 'cpp') $this->err('type', $n->line, "switch expression has invalid type '{$this->pretty($st)}'");
                if ($this->kind($st) === 'string' && !$this->isJava) $this->err('type', $n->line, "switch quantity is not an integer");
                $this->switchDepth++;
                $this->st->enter("switch (line {$n->line})", 'block', $n->line);
                $labels = [];
                foreach (array_slice($n->children, 1) as $case) {
                    if (!$case->attr('default')) {
                        $lt = $this->exprType($case->children[0]);
                        $lv = $this->constValue($case->children[0]);
                        if ($lv !== null) {
                            if (isset($labels[$lv])) $this->err('flow', $case->line, "Duplicate case value $lv");
                            $labels[$lv] = true;
                        }
                        $pr = $this->assignProblem($st, $lt, $case->children[0], 'case label');
                        if ($pr && $pr[0] === 'error') $this->err('type', $case->line, "case label does not match the switch type: " . $pr[1]);
                    }
                    foreach (array_slice($case->children, 1) as $s) $this->visitStmt($s);
                }
                $this->st->exit();
                $this->switchDepth--;
                break;
            case 'Return': $this->visitReturn($n); break;
            case 'Break':
                if ($this->loopDepth === 0 && $this->switchDepth === 0) $this->err('flow', $n->line, "'break' statement not within a loop or switch");
                break;
            case 'Continue':
                if ($this->loopDepth === 0) $this->err('flow', $n->line, "'continue' statement not within a loop");
                break;
            case 'Throw': foreach ($n->children as $c) $this->exprType($c); break;
            case 'Try':
                $this->st->enter("try (line {$n->line})", 'block', $n->line);
                foreach ($n->children[0]->children as $r) { if ($r->type === 'VarDecl') $this->visitVarDecl($r); else $this->exprType($r); }
                $this->visitStmt($n->children[1]);
                $this->st->exit();
                foreach (array_slice($n->children, 2) as $h) {
                    if ($h->type === 'Catch') {
                        $this->st->enter("catch (line {$h->line})", 'block', $h->line);
                        if ($h->attr('varName') !== '') $this->st->declare($h->attr('varName'), $h->attr('varType'), 'variable', $h->line);
                        foreach ($h->children[0]->children as $s) $this->visitStmt($s);
                        $this->st->exit();
                    } else {
                        $this->visitStmt($h->children[0]);
                    }
                }
                break;
            case 'Label': foreach ($n->children as $c) $this->visitStmt($c); break;
            case 'ClassDecl': case 'Typedef': case 'FunctionDecl': case 'Group': $this->visitItem($n); break;
            case 'Preprocessor': case 'Empty': case 'Goto': case 'Using': break;
            default:
                // unknown statement-like node: treat as expression
                $this->exprType($n);
        }
    }

    private function visitScoped(Node $n): void
    {
        if ($n->type === 'Block') { $this->visitStmt($n); return; }
        $this->st->enter("block (line {$n->line})", 'block', $n->line);
        $this->visitStmt($n);
        $this->st->exit();
    }

    private function constValue(Node $n): ?string
    {
        if ($n->type === 'Literal' && in_array($n->attr('kind'), ['int', 'char', 'string'], true)) return (string)$n->attr('value');
        if ($n->type === 'Unary' && $n->attr('op') === '-' && $n->children[0]->type === 'Literal') return '-' . $n->children[0]->attr('value');
        return null;
    }

    private function checkCondition(Node $cond, string $kw): void
    {
        $t = $this->exprType($cond);
        if ($cond->type === 'Assign' && $cond->attr('op') === '=' && !$this->isJava) {
            $this->warn('type', $cond->line, "Assignment '=' used as the condition of '$kw' (did you mean '=='?)");
        }
        $k = $this->kind($t);
        if ($this->isJava && $k !== 'bool' && $k !== 'unknown') {
            $hint = $cond->type === 'Assign' ? " (assignment '=' used where a comparison '==' was probably intended)" : '';
            $this->err('type', $cond->line, "incompatible types: {$this->pretty($t)} cannot be converted to boolean in '$kw' condition$hint");
        } elseif (!$this->isJava && in_array($k, ['string', 'class'], true) && $this->lang === 'cpp') {
            $this->err('type', $cond->line, "'$kw' condition of type '{$this->pretty($t)}' cannot be converted to bool");
        }
    }

    private function visitReturn(Node $n): void
    {
        $fn = $this->curFn;
        if ($fn === null) return;
        $fn['returns']++; $this->curFn['returns']++;
        $has = !empty($n->children);
        $vt = $has ? $this->exprType($n->children[0]) : 'void';
        if ($fn['ctor'] || $this->normalize($fn['ret']) === 'void') {
            if ($has) {
                $sev = $this->isC ? 'warning' : 'error';
                $this->report($sev, 'function', $n->line, "'return' with a value in " . ($fn['ctor'] ? 'constructor' : "function '{$fn['name']}' returning void") . ($this->isJava ? ' (incompatible types: unexpected return value)' : ''));
            }
            return;
        }
        if (!$has) {
            $sev = $this->isC ? 'warning' : 'error';
            $this->report($sev, 'function', $n->line, "'return' with no value in function '{$fn['name']}' returning '{$this->pretty($fn['ret'])}'");
            return;
        }
        $pr = $this->assignProblem($fn['ret'], $vt, $n->children[0], 'return');
        if ($pr) $this->report($pr[0], 'type', $n->line, "Invalid return from '{$fn['name']}' (returns '{$this->pretty($fn['ret'])}'): " . $pr[1]);
    }

    private function checkMain(): void
    {
        if ($this->isJava) {
            $found = false;
            foreach ($this->classes as $c) {
                foreach ($c['methods']['main'] ?? [] as $s) if (count($s['params']) === 1 && !$s['proto']) $found = true;
            }
            if (!$found && $this->classes) $this->warn('function', 1, "No 'public static void main(String[] args)' method found - the program cannot be run");
        } elseif (!isset($this->functions['main']) || array_filter($this->functions['main'], fn($s) => !$s['proto']) === []) {
            $this->err('function', 1, "Undefined reference to 'main' - the program has no main() function");
        }
    }

    // -------------------------------------------------------------- expressions
    private function exprType(Node $n): string
    {
        switch ($n->type) {
            case 'Literal':
                switch ($n->attr('kind')) {
                    case 'int': return preg_match('/[lL]$/', (string)$n->attr('value')) ? 'long' : 'int';
                    case 'float': return 'float';
                    case 'double': return 'double';
                    case 'char': return 'char';
                    case 'bool': return 'bool';
                    case 'null': return 'null';
                    case 'string': return $this->isC ? 'char*' : 'string';
                }
                return 'unknown';
            case 'Ident': return $this->identType($n);
            case 'TypeRef': return $n->attr('typeName');
            case 'Binary': return $this->binaryType($n);
            case 'Assign': return $this->assignType($n);
            case 'Unary': return $this->unaryType($n);
            case 'Postfix': {
                $t = $this->exprType($n->children[0]);
                $this->checkModifiable($n->children[0], $n->line);
                if (in_array($this->kind($t), ['string', 'class', 'bool'], true) && ($this->isJava || $this->kind($t) !== 'bool')) $this->err('type', $n->line, "Invalid operand of type '{$this->pretty($t)}' for '{$n->attr('op')}'");
                return $t;
            }
            case 'Ternary': {
                $this->checkCondition($n->children[0], '?:');
                $a = $this->exprType($n->children[1]); $b = $this->exprType($n->children[2]);
                if ($this->kind($a) === 'int' && $this->kind($b) === 'float') return $b;
                if ($a === 'null') return $b;
                return $a;
            }
            case 'Comma': $this->exprType($n->children[0]); return $this->exprType($n->children[1]);
            case 'Call': return $this->callType($n);
            case 'Index': {
                $bt = $this->exprType($n->children[0]);
                $it = $this->exprType($n->children[1]);
                $bk = $this->kind($bt);
                if (in_array($bk, ['array', 'ptr'], true) && in_array($this->kind($it), ['float', 'string', 'class'], true)) $this->err('type', $n->line, "Array subscript must be an integer but has type '{$this->pretty($it)}'");
                if (in_array($bk, ['int', 'float', 'bool'], true)) $this->err('type', $n->line, "Subscripted value is not an array or pointer (type '{$this->pretty($bt)}')");
                return in_array($bk, ['array', 'ptr'], true) ? $this->elementOf($bt) : 'unknown';
            }
            case 'Member': return $this->memberType($n);
            case 'Cast': $this->exprType($n->children[0]); return $n->attr('typeName');
            case 'New': {
                foreach ($n->children as $c) $this->exprType($c);
                $t = $n->attr('typeName');
                if ($n->attr('isArray')) return $t . '[]';
                return $this->isJava ? $t : $t . '*';
            }
            case 'Delete': $this->exprType($n->children[0]); return 'void';
            case 'Sizeof': foreach ($n->children as $c) $this->exprType($c); return 'long';
            case 'InitList': foreach ($n->children as $c) $this->exprType($c); return 'unknown';
            case 'CtorArgs': foreach ($n->children as $c) $this->exprType($c); return 'unknown';
        }
        return 'unknown';
    }

    private function identType(Node $n): string
    {
        $name = preg_replace('/<.*>$/', '', $n->attr('name'));
        if ($n->attr('keyword')) {
            if ($name === 'this') return end($this->classStack) ?: 'unknown';
            return 'unknown';
        }
        if ($n->attr('qualified')) {
            $parts = explode('::', $name);
            $head = $parts[0];
            if ($head === 'std' || isset($this->classes[$head]) || $this->st->lookup($head)) return 'unknown';
            return 'unknown'; // namespaces we do not model
        }
        $sym = $this->st->lookup($name);
        if ($sym) return $sym['type'];
        if (isset($this->library[$name]) || isset($this->macros[$name])) return 'unknown';
        if (isset($this->functions[$name])) return 'unknown'; // function name used as a value (pointer / callback)
        if (isset($this->classes[$name]) || in_array($name, $this->profile['knownTypes'], true) || isset($this->opaque[$name])) return 'unknown';
        foreach (array_reverse($this->classStack) as $c) {
            if ($this->findField($c, $name) || $this->findMethods($c, $name)) return 'unknown';
            if ($this->classHasUnknownBase($c) && isset($this->classes[$c]) && $this->classes[$c]['bases']) return 'unknown';
        }
        if ($this->isJava && (ctype_upper($name[0]) || in_array($name, ['java', 'javax', 'length'], true))) return 'unknown'; // class names / packages
        $this->reportUndeclared($name, $n->line);
        return 'unknown';
    }

    private function reportUndeclared(string $name, int $line): void
    {
        $closed = $this->st->closedScopeInfo($name);
        if ($closed) {
            $this->err('scope', $line, "Scope violation: '$name' is used outside the block where it was declared (declared at line {$closed['line']} in {$closed['scope']})");
        } else {
            $this->err('undeclared', $line, "Use of undeclared identifier '$name'" . ($this->isJava ? ' (cannot find symbol)' : ''));
        }
    }

    private function binaryType(Node $n): string
    {
        $op = $n->attr('op');
        $lt = $this->exprType($n->children[0]);
        $rt = $this->exprType($n->children[1]);
        $lk = $this->kind($lt); $rk = $this->kind($rt);
        $L = $this->pretty($lt); $R = $this->pretty($rt);
        $bad = fn(string $why = '') => $this->err('type', $n->line, "Invalid operands to binary '$op' (have '$L' and '$R')" . ($why ? ": $why" : ''));

        if ($op === 'instanceof') return 'bool';
        if (in_array($op, ['&&', '||'], true)) {
            if ($this->isJava) {
                foreach ([[$lk, $L], [$rk, $R]] as [$k, $t]) if ($k !== 'bool' && $k !== 'unknown') { $bad("operands of '$op' must be boolean"); break; }
            } else {
                foreach ([[$lk, $L], [$rk, $R]] as [$k, $t]) if (in_array($k, ['class'], true) || ($k === 'string' && $this->lang === 'cpp')) { $bad("'$t' cannot be used as a condition"); break; }
            }
            return 'bool';
        }
        if (in_array($op, ['==', '!=', '<', '>', '<=', '>='], true)) {
            if ($lk !== 'unknown' && $rk !== 'unknown') {
                $numeric = fn($k) => in_array($k, ['int', 'float'], true);
                if (in_array($op, ['<', '>', '<=', '>='], true) && ($lk === 'bool' && $this->isJava || $rk === 'bool' && $this->isJava || $lk === 'class' || $rk === 'class')) $bad();
                elseif ($this->isJava && $numeric($lk) && in_array($rk, ['bool', 'string', 'class', 'array'], true)) $bad('incomparable types');
                elseif ($this->isJava && $numeric($rk) && in_array($lk, ['bool', 'string', 'class', 'array'], true)) $bad('incomparable types');
                elseif ($this->isJava && $lk === 'bool' && in_array($rk, ['string'], true)) $bad('incomparable types');
                elseif (!$this->isJava && (($lk === 'class' && $rk !== 'class') || ($rk === 'class' && $lk !== 'class')) && $this->lang === 'c') $bad();
                elseif (!$this->isJava && $lk === 'string' && $numeric($rk) && $this->lang === 'cpp') $bad();
                elseif (!$this->isJava && $rk === 'string' && $numeric($lk) && $this->lang === 'cpp') $bad();
            }
            if ($this->isC && $lk === 'ptr' && $rk === 'ptr' && in_array($op, ['==', '!='], true) && false) $bad();
            return 'bool';
        }
        // C++ stream operators
        if ($this->lang === 'cpp' && in_array($op, ['<<', '>>'], true) && ($lk === 'unknown' || $lk === 'class')) return $lt;

        // arithmetic / bitwise
        if ($op === '+' && ($lk === 'string' || $rk === 'string')) {
            if ($this->isJava) return 'String';
            if ($this->isC) { return 'unknown'; }
            if ($lk === 'string' && $rk === 'string' || $lk === 'string' && $rk === 'ptr' || $rk === 'string' && $lk === 'ptr') return 'string';
            if ($lk === 'unknown' || $rk === 'unknown') return 'unknown';
            $bad("cannot add a '" . ($lk === 'string' ? $R : $L) . "' to a string (use std::to_string)");
            return 'string';
        }
        if ($lk === 'unknown' || $rk === 'unknown') {
            return $lk === 'unknown' && $rk === 'unknown' ? 'unknown' : ($lk === 'unknown' ? ($rk === 'ptr' ? $rt : 'unknown') : ($lk === 'ptr' ? $lt : 'unknown'));
        }
        if (in_array($lk, ['ptr', 'array'], true) || in_array($rk, ['ptr', 'array'], true)) {
            if ($this->isJava) { $bad(); return 'unknown'; }
            if (in_array($op, ['+', '-'], true)) return in_array($lk, ['ptr', 'array'], true) ? $lt : $rt;
            if ($lk === 'ptr' && $rk === 'ptr' && false) return 'long';
            $bad(); return 'unknown';
        }
        foreach ([[$lk, $lt], [$rk, $rt]] as [$k, $t]) {
            if (in_array($k, ['string', 'class', 'void'], true)) { $bad(); return 'unknown'; }
        }
        if ($lk === 'bool' && $rk === 'bool' && in_array($op, ['&', '|', '^'], true)) return 'bool';
        if (($lk === 'bool' || $rk === 'bool') && $this->isJava) { $bad(); return 'unknown'; }
        if ($lk === 'float' || $rk === 'float') {
            if (in_array($op, ['&', '|', '^', '<<', '>>', '>>>'], true)) { $bad('bitwise operators need integer operands'); return 'int'; }
            if ($op === '%' && !$this->isJava) { $bad("'%' needs integer operands"); return 'int'; }
        }
        if (in_array($op, ['/', '%'], true) && $n->children[1]->type === 'Literal' && in_array($n->children[1]->attr('kind'), ['int'], true)
            && preg_match('/^(0+|0[xX]0+)$/', (string)$n->children[1]->attr('value')) && $lk === 'int') {
            $this->warn('type', $n->line, "Integer division by zero" . ($this->isJava ? ' (throws ArithmeticException at run time)' : ' (undefined behaviour)'));
        }
        // numeric promotion
        $r = max($this->rank($lt), $this->rank($rt), 3);
        if ($lk === 'bool' && $rk === 'bool') return 'int';
        return $r >= 6 ? 'double' : ($r === 5 ? 'float' : ($r === 4 ? 'long' : 'int'));
    }

    private function unaryType(Node $n): string
    {
        $op = $n->attr('op');
        $t = $this->exprType($n->children[0]);
        $k = $this->kind($t);
        $T = $this->pretty($t);
        switch ($op) {
            case '!':
                if ($this->isJava && $k !== 'bool' && $k !== 'unknown') $this->err('type', $n->line, "Bad operand type '$T' for unary operator '!'");
                return 'bool';
            case '&': return $k === 'unknown' ? 'unknown' : $t . '*';
            case '*':
                if (in_array($k, ['int', 'float', 'bool'], true)) $this->err('type', $n->line, "Invalid type argument of unary '*' (have '$T')");
                return in_array($k, ['ptr', 'array'], true) ? $this->elementOf($t) : 'unknown';
            case '++': case '--':
                $this->checkModifiable($n->children[0], $n->line);
                if (in_array($k, ['string', 'class'], true) || ($k === 'bool' && $this->isJava)) $this->err('type', $n->line, "Invalid operand of type '$T' for '$op'");
                return $t;
            case '-': case '+':
                if (in_array($k, ['string', 'class', 'array'], true) || ($k === 'bool' && $this->isJava)) $this->err('type', $n->line, "Bad operand type '$T' for unary operator '$op'");
                return $k === 'int' && $this->rank($t) < 3 ? 'int' : $t;
            case '~':
                if ($k === 'float' || $k === 'string' || $k === 'class') $this->err('type', $n->line, "Bad operand type '$T' for unary operator '~'");
                return $t;
        }
        return $t;
    }

    private function checkModifiable(Node $target, int $line): void
    {
        if ($target->type === 'Ident' && !$target->attr('qualified')) {
            $sym = $this->st->lookup($target->attr('name'));
            if ($sym && $sym['const'] && $sym['kind'] !== 'macro') {
                $this->err('type', $line, "Assignment to read-only variable '{$target->attr('name')}' (declared " . ($this->isJava ? 'final' : 'const') . " at line {$sym['line']})");
            } elseif ($sym && $sym['kind'] === 'enumerator') {
                $this->err('type', $line, "Cannot assign to enumerator '{$target->attr('name')}'");
            } elseif ($sym && in_array($sym['kind'], ['function', 'class'], true)) {
                $this->err('type', $line, "Cannot assign to '{$target->attr('name')}': it is a {$sym['kind']}");
            }
        } elseif (in_array($target->type, ['Literal', 'Call', 'Binary'], true) && !($target->type === 'Call' && $this->lang === 'cpp')) {
            $this->err('type', $line, "Left side of assignment is not a modifiable variable");
        }
    }

    private function assignType(Node $n): string
    {
        $op = $n->attr('op');
        $target = $n->children[0];
        $lt = $this->exprType($target);
        $rt = $this->exprType($n->children[1]);
        $this->checkModifiable($target, $n->line);
        if ($op === '=') {
            $pr = $this->assignProblem($lt, $rt, $n->children[1], 'assignment');
            if ($pr) {
                $name = $target->type === 'Ident' ? " to '{$target->attr('name')}'" : '';
                $this->report($pr[0], 'type', $n->line, "Type mismatch in assignment$name: " . $pr[1]);
            }
            return $lt;
        }
        $lk = $this->kind($lt); $rk = $this->kind($rt);
        if ($lk === 'unknown' || $rk === 'unknown') return $lt;
        $L = $this->pretty($lt); $R = $this->pretty($rt);
        if ($op === '+=' && $lk === 'string') {
            if (!$this->isJava && !in_array($rk, ['string', 'ptr', 'int'], true) || $this->isJava && false) $this->err('type', $n->line, "Invalid operands for '+=' (have '$L' and '$R')");
            return $lt;
        }
        if (in_array($lk, ['string', 'class', 'array'], true) || in_array($rk, ['string', 'class', 'array'], true) || ($lk === 'bool' && $this->isJava) || ($rk === 'bool' && $this->isJava)) {
            if (!($lk === 'ptr')) $this->err('type', $n->line, "Invalid operands for '$op' (have '$L' and '$R')");
        } elseif ($lk === 'ptr' && !in_array($op, ['+=', '-='], true)) {
            $this->err('type', $n->line, "Invalid operands for '$op' (have '$L' and '$R')");
        } elseif (($lk === 'float' || $rk === 'float') && in_array($op, ['%=', '&=', '|=', '^=', '<<=', '>>=', '>>>='], true) && !($op === '%=' && $this->isJava)) {
            $this->err('type', $n->line, "Invalid operands for '$op' (have '$L' and '$R'): integer operands required");
        }
        return $lt;
    }

    private function memberType(Node $n): string
    {
        $ot = $this->exprType($n->children[0]);
        $name = $n->attr('name');
        $cls = $this->normalize(rtrim($ot, '*'));
        $cls = preg_replace('/\*+$/', '', $cls);
        $k = $this->kind($ot);
        if (in_array($k, ['int', 'float', 'bool'], true) && !$this->isJava || $this->isJava && in_array($k, ['int', 'float', 'bool'], true) && $this->isPrimitive($ot)) {
            $this->err('type', $n->line, "Request for member '$name' in something that is not a class or struct (type '{$this->pretty($ot)}')");
            return 'unknown';
        }
        if ($this->isJava && $k === 'array') return $name === 'length' ? 'int' : 'unknown';
        if (!isset($this->classes[$cls])) return 'unknown';
        $f = $this->findField($cls, $name);
        if ($f) return $f['type'];
        if ($this->findMethods($cls, $name)) return 'unknown';
        if (!$this->classHasUnknownBase($cls) && !in_array($name, ['toString', 'equals', 'hashCode', 'getClass', 'name', 'ordinal', 'values', 'valueOf', 'compareTo'], true)) {
            $this->err('undeclared', $n->line, "'$cls' has no member named '$name'" . ($this->isJava ? ' (cannot find symbol)' : ''));
        }
        return 'unknown';
    }

    private function isPrimitive(string $t): bool
    {
        return in_array($this->normalize($t), ['int', 'long', 'short', 'byte', 'char', 'float', 'double', 'boolean'], true);
    }

    private function callType(Node $n): string
    {
        $callee = $n->children[0];
        $args = array_slice($n->children, 1);
        $argTypes = array_map(fn($a) => $this->exprType($a), $args);
        $argc = count($args);

        if ($callee->type === 'Member') {
            $ot = $this->exprType($callee->children[0]);
            $cls = preg_replace('/\*+$/', '', $this->normalize($ot));
            $mname = $callee->attr('name');
            if (isset($this->classes[$cls]) && $this->kind($ot) !== 'unknown') {
                $sigs = $this->findMethods($cls, $mname);
                if ($sigs) return $this->checkCall($mname, $sigs, $args, $argTypes, $n->line, true);
                if ($this->findField($cls, $mname)) return 'unknown';
                if (!$this->classHasUnknownBase($cls) && !in_array($mname, ['toString', 'equals', 'hashCode', 'getClass', 'name', 'ordinal', 'compareTo', 'values', 'valueOf'], true)) {
                    $this->err('function', $n->line, "'$cls' has no method named '$mname'" . ($this->isJava ? ' (cannot find symbol)' : ''));
                }
                return 'unknown';
            }
            if ($this->isJava && $this->kind($ot) === 'string') return $this->stringMethodType($mname);
            if ($this->isJava && $callee->children[0]->type === 'Ident' && $callee->children[0]->attr('name') === 'Math') {
                return in_array($mname, ['max', 'min', 'abs']) ? 'unknown' : (in_array($mname, ['sqrt', 'pow', 'sin', 'cos', 'tan', 'log', 'exp', 'ceil', 'floor', 'random']) ? 'double' : 'unknown');
            }
            return 'unknown';
        }
        if ($callee->type === 'Ident') {
            $name = preg_replace('/<.*>$/', '', $callee->attr('name'));
            if ($callee->attr('qualified')) {
                $parts = explode('::', $name); $m = array_pop($parts); $c = array_pop($parts);
                if (isset($this->classes[$c]) && ($sigs = $this->findMethods($c, $m))) return $this->checkCall($m, $sigs, $args, $argTypes, $n->line, false);
                return $this->profile['returns'][$m] ?? 'unknown';
            }
            if ($callee->attr('keyword')) return 'unknown'; // this(...) / super(...)
            $sym = $this->st->lookup($name);
            if ($sym && in_array($sym['kind'], ['variable', 'parameter', 'field'], true) && in_array($this->kind($sym['type']), ['int', 'float', 'bool', 'string'], true)) {
                $this->err('function', $n->line, "'$name' is not a function (it is a variable of type '{$this->pretty($sym['type'])}')");
                return 'unknown';
            }
            // innermost class first (methods), then globals
            foreach (array_reverse($this->classStack) as $c) {
                $sigs = $this->findMethods($c, $name);
                if ($sigs) return $this->checkCall($name, $sigs, $args, $argTypes, $n->line, true);
                if (isset($this->classes[$c]) && $this->normalize($c) === $name) return $name; // constructor-style call
            }
            if (isset($this->functions[$name])) {
                if (!$this->isJava && empty($this->classStack) && !isset($this->declaredFns[$name]) && $this->curFn !== null) {
                    $first = $this->functions[$name][0]['line'];
                    $this->err('function', $n->line, "Function '$name' is used before it is declared (it appears at line $first) - add a prototype before use");
                }
                return $this->checkCall($name, $this->functions[$name], $args, $argTypes, $n->line, false);
            }
            if (isset($this->macros[$name])) return 'unknown';
            if (isset($this->library[$name]) || isset($this->classes[$name]) || in_array($name, $this->profile['knownTypes'], true) || isset($this->opaque[$name])) {
                return $this->profile['returns'][$name] ?? (isset($this->classes[$name]) ? $name : 'unknown');
            }
            if ($sym) return 'unknown'; // function pointer / callable variable
            if ($this->isJava) {
                foreach (array_reverse($this->classStack) as $c) if ($this->classHasUnknownBase($c) && ($this->classes[$c]['bases'] ?? [])) return 'unknown';
                $this->err('function', $n->line, "Cannot find symbol: method '$name' (no such method in this class)");
            } elseif ($this->isC) {
                $this->err('function', $n->line, "Implicit declaration of function '$name' - it is never declared (missing #include or prototype?)");
            } else {
                $this->err('function', $n->line, "'$name' was not declared in this scope (undeclared function)");
            }
            return 'unknown';
        }
        $this->exprType($callee);
        return 'unknown';
    }

    private function stringMethodType(string $m): string
    {
        $map = ['length' => 'int', 'charAt' => 'char', 'indexOf' => 'int', 'lastIndexOf' => 'int', 'compareTo' => 'int', 'equals' => 'bool', 'isEmpty' => 'bool',
                'contains' => 'bool', 'startsWith' => 'bool', 'endsWith' => 'bool', 'substring' => 'String', 'toUpperCase' => 'String', 'toLowerCase' => 'String', 'trim' => 'String'];
        return $map[$m] ?? 'unknown';
    }

    /** Check argument count/types against candidate signatures; returns the return type. */
    private function checkCall(string $name, array $sigs, array $args, array $argTypes, int $line, bool $isMethod): string
    {
        $argc = count($args);
        $kind = $isMethod ? 'method' : 'function';
        $match = array_values(array_filter($sigs, fn($s) => $argc >= $s['min'] && $argc <= $s['max']));
        if (!$match) {
            if (count($sigs) === 1) {
                $s = $sigs[0];
                $exp = $s['max'] === PHP_INT_MAX ? "at least {$s['min']}" : ($s['min'] === $s['max'] ? (string)$s['max'] : "{$s['min']} to {$s['max']}");
                $this->err('function', $line, "Wrong number of arguments in call to $kind '$name': expected $exp but $argc " . ($argc === 1 ? 'was' : 'were') . " given (declared at line {$s['line']})");
            } else {
                $this->err('function', $line, "No overload of $kind '$name' accepts $argc argument" . ($argc === 1 ? '' : 's'));
            }
            return $sigs[0]['ret'] ?? 'unknown';
        }
        if (count($match) === 1) {
            $s = $match[0];
            foreach ($args as $i => $a) {
                $p = $s['params'][$i] ?? null;
                if (!$p || !empty($p['variadic'])) break;
                $pt = $this->normalize($p['type']);
                $pr = $this->assignProblem($pt, $argTypes[$i], $a, 'argument');
                if ($pr) $this->report($pr[0], 'type', $line, "Argument " . ($i + 1) . " of $kind '$name' (parameter '{$p['name']}' of type '{$this->pretty($pt)}'): " . $pr[1]);
            }
        } else {
            // overloaded: error only if no candidate is compatible
            $anyOk = false;
            foreach ($match as $s) {
                $ok = true;
                foreach ($args as $i => $a) {
                    $p = $s['params'][$i] ?? null;
                    if (!$p || !empty($p['variadic'])) break;
                    $pr = $this->assignProblem($this->normalize($p['type']), $argTypes[$i], $a, 'argument');
                    if ($pr && $pr[0] === 'error') { $ok = false; break; }
                }
                if ($ok) { $anyOk = true; break; }
            }
            if (!$anyOk) $this->err('function', $line, "No overload of $kind '$name' matches the argument types");
        }
        $ret = $match[0]['ret'];
        return $match[0]['ctor'] ? 'unknown' : $ret;
    }
}
