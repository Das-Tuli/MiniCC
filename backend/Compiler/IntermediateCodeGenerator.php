<?php
require_once __DIR__ . '/Node.php';

/**
 * IntermediateCodeGenerator - Phase 4: Three-Address Code (TAC).
 *
 * Every instruction has at most one operator and up to two operands; results go to compiler
 * temporaries (t1, t2 ...) or named variables. Control flow uses labels and (un)conditional jumps.
 * Short-circuit && / || and ?: are expanded into jumps. Language-specific I/O is normalised:
 *   C++  cout << a << endl   ->  print a ; println      cin >> x -> read x
 *   Java System.out.println(x) -> println x
 *
 * Each instruction: ['op', 'a1', 'a2', 'res', 'text'] (quadruple + printable form).
 */
class IntermediateCodeGenerator
{
    private array $code = [];
    private int $tmp = 0;
    private int $lbl = 0;
    private int $maxTemps = 0;
    private array $breakStack = [];
    private array $continueStack = [];
    private string $lang = 'c';

    public function generate(Node $program): array
    {
        $this->code = []; $this->tmp = 0; $this->lbl = 0; $this->maxTemps = 0;
        $this->breakStack = []; $this->continueStack = [];
        $this->lang = $program->attr('language', 'c');

        $globals = [];
        foreach ($program->children as $item) $this->topLevel($item, $globals);

        $all = [];
        if ($globals) {
            $all[] = $this->mk('func', '', '', '__globals', 'func __globals:');
            foreach ($globals as $g) $all[] = $g;
            $all[] = $this->mk('endfunc', '', '', '', 'endfunc');
        }
        $all = array_merge($all, $this->code);
        $lines = []; $n = 0; $labels = 0;
        foreach ($all as $i) {
            $isLabel = $i['op'] === 'label' || $i['op'] === 'func' || $i['op'] === 'endfunc' || $i['op'] === 'class';
            if ($i['op'] === 'label') $labels++;
            $lines[] = ($isLabel ? '' : '    ') . $i['text'];
            if (!$isLabel) $n++;
        }
        return ['instructions' => $all, 'text' => implode("\n", $lines), 'stats' => ['instructions' => $n, 'temporaries' => $this->maxTemps, 'labels' => $labels]];
    }

    // ------------------------------------------------------------ helpers
    private function mk(string $op, string $a1, string $a2, string $res, string $text): array
    {
        return ['op' => $op, 'a1' => $a1, 'a2' => $a2, 'res' => $res, 'text' => $text];
    }
    private function emit(string $op, string $a1, string $a2, string $res, string $text): void
    {
        $this->code[] = $this->mk($op, $a1, $a2, $res, $text);
    }
    private function newTemp(): string
    {
        $this->tmp++; $this->maxTemps = max($this->maxTemps, $this->tmp);
        return 't' . $this->tmp;
    }
    private function newLabel(): string { return 'L' . (++$this->lbl); }
    private function label(string $l): void { $this->emit('label', '', '', $l, $l . ':'); }
    private function jump(string $l): void { $this->emit('goto', '', '', $l, "goto $l"); }

    private function nodeText(Node $n): string
    {
        switch ($n->type) {
            case 'Ident': return $n->attr('name');
            case 'Member': return $this->nodeText($n->children[0]) . $n->attr('op') . $n->attr('name');
            case 'Index': return $this->nodeText($n->children[0]) . '[' . $this->nodeText($n->children[1]) . ']';
            case 'Literal': return (string)$n->attr('value');
            case 'Call': return $this->nodeText($n->children[0]) . '(...)';
        }
        return '<expr>';
    }

    // ---------------------------------------------------------- top level
    private function topLevel(Node $n, array &$globals): void
    {
        switch ($n->type) {
            case 'FunctionDecl': $this->genFunction($n, ''); break;
            case 'ClassDecl': $this->classDecl($n); break;
            case 'Namespace': case 'LinkageBlock': case 'Group':
                foreach ($n->children as $c) $this->topLevel($c, $globals);
                break;
            case 'Typedef': foreach ($n->children as $c) $this->topLevel($c, $globals); break;
            case 'VarDecl': {
                $saved = $this->code; $this->code = [];
                $this->varDecl($n);
                foreach ($this->code as $i) $globals[] = $i;
                $this->code = $saved;
                break;
            }
        }
    }

    private function classDecl(Node $c): void
    {
        $name = $c->attr('name');
        if ($c->attr('forward')) return;
        $hasCode = false;
        foreach ($c->children as $m) if (($m->type === 'FunctionDecl' && !$m->attr('proto', true)) || $m->type === 'ClassDecl' || $m->type === 'Block') $hasCode = true;
        if (!$hasCode) return;
        $this->emit('class', '', '', $name, "class $name:");
        foreach ($c->children as $m) {
            if ($m->type === 'FunctionDecl') $this->genFunction($m, $name);
            elseif ($m->type === 'ClassDecl') $this->classDecl($m);
            elseif ($m->type === 'Block') { $this->emit('func', '', '', "$name.<clinit>", "func $name.<clinit>:"); $this->tmp = 0; $this->block($m); $this->emit('endfunc', '', '', '', 'endfunc'); }
        }
    }

    private function genFunction(Node $f, string $cls): void
    {
        if ($f->attr('proto', true) || !$f->children) return;
        $name = $f->attr('name');
        if ($cls !== '' && strpos($name, '::') === false) $name = "$cls.$name";
        $params = implode(', ', array_filter(array_map(fn($p) => $p['name'], $f->attr('params', []))));
        $this->tmp = 0;
        $this->emit('func', '', '', $name, "func $name($params):");
        $this->block($f->children[0]);
        $this->emit('endfunc', '', '', '', 'endfunc');
    }

    // ---------------------------------------------------------- statements
    private function block(Node $b): void
    {
        foreach ($b->children as $s) $this->stmt($s);
    }

    private function stmt(Node $n): void
    {
        switch ($n->type) {
            case 'Block': $this->block($n); break;
            case 'VarDecl': $this->varDecl($n); break;
            case 'ExprStmt': $this->expr($n->children[0], true); $this->tmp = 0; break;
            case 'If': {
                $c = $this->expr($n->children[0]);
                $else = $this->newLabel();
                $this->emit('ifFalse', $c, '', $else, "ifFalse $c goto $else");
                $this->stmt($n->children[1]);
                if (isset($n->children[2])) {
                    $end = $this->newLabel();
                    $this->jump($end);
                    $this->label($else);
                    $this->stmt($n->children[2]);
                    $this->label($end);
                } else {
                    $this->label($else);
                }
                break;
            }
            case 'While': {
                $start = $this->newLabel(); $end = $this->newLabel();
                $this->label($start);
                $c = $this->expr($n->children[0]);
                $this->emit('ifFalse', $c, '', $end, "ifFalse $c goto $end");
                $this->loop($start, $end, fn() => $this->stmt($n->children[1]));
                $this->jump($start);
                $this->label($end);
                break;
            }
            case 'DoWhile': {
                $start = $this->newLabel(); $cond = $this->newLabel(); $end = $this->newLabel();
                $this->label($start);
                $this->loop($cond, $end, fn() => $this->stmt($n->children[0]));
                $this->label($cond);
                $c = $this->expr($n->children[1]);
                $this->emit('if', $c, '', $start, "if $c goto $start");
                $this->label($end);
                break;
            }
            case 'For': {
                [$init, $cond, $upd, $body] = $n->children;
                $start = $this->newLabel(); $cont = $this->newLabel(); $end = $this->newLabel();
                if ($init->type !== 'Empty') $this->stmt($init);
                $this->label($start);
                if ($cond->type !== 'Empty') {
                    $c = $this->expr($cond);
                    $this->emit('ifFalse', $c, '', $end, "ifFalse $c goto $end");
                }
                $this->loop($cont, $end, fn() => $this->stmt($body));
                $this->label($cont);
                if ($upd->type !== 'Empty') $this->expr($upd, true);
                $this->jump($start);
                $this->label($end);
                break;
            }
            case 'ForEach': {
                $it = 'it' . (++$this->lbl);
                $src = $this->expr($n->children[0]);
                $this->emit('iter', $src, '', $it, "$it = iterator $src");
                $start = $this->newLabel(); $end = $this->newLabel();
                $this->label($start);
                $h = $this->newTemp();
                $this->emit('hasnext', $it, '', $h, "$h = hasnext $it");
                $this->emit('ifFalse', $h, '', $end, "ifFalse $h goto $end");
                $var = $n->attr('varName');
                $this->emit('next', $it, '', $var, "$var = next $it");
                $this->loop($start, $end, fn() => $this->stmt($n->children[1]));
                $this->jump($start);
                $this->label($end);
                break;
            }
            case 'Switch': $this->switchStmt($n); break;
            case 'Return': {
                if ($n->children) { $v = $this->expr($n->children[0]); $this->emit('return', $v, '', '', "return $v"); }
                else $this->emit('return', '', '', '', 'return');
                break;
            }
            case 'Break': if ($this->breakStack) $this->jump(end($this->breakStack)); break;
            case 'Continue': if ($this->continueStack) $this->jump(end($this->continueStack)); break;
            case 'Goto': $this->jump($n->attr('label')); break;
            case 'Label': $this->label($n->attr('label')); foreach ($n->children as $c) $this->stmt($c); break;
            case 'Throw':
                if ($n->children) { $v = $this->expr($n->children[0]); $this->emit('throw', $v, '', '', "throw $v"); }
                else $this->emit('throw', '', '', '', 'throw');
                break;
            case 'Try': {
                $end = $this->newLabel();
                $this->emit('try', '', '', '', 'try_begin');
                foreach ($n->children[0]->children as $r) { if ($r->type === 'VarDecl') $this->varDecl($r); else $this->expr($r, true); }
                $this->block($n->children[1]);
                $this->emit('try', '', '', '', 'try_end');
                $this->jump($end);
                foreach (array_slice($n->children, 2) as $h) {
                    if ($h->type === 'Catch') {
                        $l = $this->newLabel();
                        $this->label($l);
                        $this->emit('catch', $h->attr('varType'), '', $h->attr('varName'), trim('catch ' . $h->attr('varType') . ' ' . $h->attr('varName')));
                        $this->block($h->children[0]);
                        $this->jump($end);
                    } else {
                        $this->emit('finally', '', '', '', 'finally:');
                        $this->block($h->children[0]);
                    }
                }
                $this->label($end);
                break;
            }
            case 'ClassDecl': $this->classDecl($n); break;
            case 'FunctionDecl': $this->genFunction($n, ''); break;
        }
    }

    private function loop(string $cont, string $brk, callable $body): void
    {
        $this->continueStack[] = $cont; $this->breakStack[] = $brk;
        $body();
        array_pop($this->continueStack); array_pop($this->breakStack);
    }

    private function switchStmt(Node $n): void
    {
        $s = $this->expr($n->children[0]);
        $end = $this->newLabel();
        $cases = array_slice($n->children, 1);
        $labels = []; $default = null;
        foreach ($cases as $i => $case) {
            $labels[$i] = $this->newLabel();
            if ($case->attr('default')) { $default = $labels[$i]; continue; }
            $v = $this->expr($case->children[0]);
            $t = $this->newTemp();
            $this->emit('==', $s, $v, $t, "$t = $s == $v");
            $this->emit('if', $t, '', $labels[$i], "if $t goto {$labels[$i]}");
        }
        $this->jump($default ?? $end);
        $this->breakStack[] = $end;
        foreach ($cases as $i => $case) {
            $this->label($labels[$i]);
            foreach (array_slice($case->children, 1) as $st) $this->stmt($st);
        }
        array_pop($this->breakStack);
        $this->label($end);
    }

    private function varDecl(Node $vd): void
    {
        foreach ($vd->children as $d) {
            $name = $d->attr('name');
            $kids = $d->children;
            $init = $d->attr('hasInit') ? end($kids) : null;
            $dimNodes = array_slice($kids, 0, count($kids) - ($init ? 1 : 0));
            if ($init === null || $init->type === 'InitList') {
                if ($dimNodes) {
                    $sizes = array_map(fn($x) => $this->expr($x), $dimNodes);
                    $this->emit('alloc', $name, implode('*', $sizes), $name, 'alloc ' . $name . ', ' . implode(' * ', $sizes));
                }
            }
            if ($init === null) continue;
            if ($init->type === 'InitList') { $this->initList($name, $init, []); }
            elseif ($init->type === 'CtorArgs') {
                foreach ($init->children as $a) { $v = $this->expr($a); $this->emit('param', $v, '', '', "param $v"); }
                $c = count($init->children);
                $base = $vd->attr('base', 'object');
                $this->emit('call', "$base.<init>", (string)$c, $name, "$name = call $base.<init>, $c");
            } else {
                $v = $this->expr($init);
                $this->emit('=', $v, '', $name, "$name = $v");
            }
            $this->tmp = 0;
        }
    }

    private function initList(string $name, Node $list, array $path): void
    {
        foreach ($list->children as $i => $e) {
            $p = array_merge($path, [$i]);
            if ($e->type === 'InitList') { $this->initList($name, $e, $p); continue; }
            $v = $this->expr($e);
            $target = $name . implode('', array_map(fn($x) => "[$x]", $p));
            $this->emit('[]=', $v, '', $target, "$target = $v");
        }
    }

    // ---------------------------------------------------------- expressions
    /** Generate code for an expression; returns the operand (variable, constant or temp) holding its value. */
    private function expr(Node $n, bool $discard = false): string
    {
        switch ($n->type) {
            case 'Literal': return (string)$n->attr('value');
            case 'Ident': return $n->attr('name');
            case 'TypeRef': return $n->attr('typeName');
            case 'Binary': return $this->binary($n);
            case 'Assign': return $this->assign($n);
            case 'Unary': return $this->unary($n);
            case 'Postfix': {
                $target = $this->lvalueRead($n->children[0]);
                if ($discard) { // value unused: i++ behaves like ++i
                    $op = $n->attr('op') === '++' ? '+' : '-';
                    $new = $this->newTemp();
                    $this->emit($op, $target['value'], '1', $new, "$new = {$target['value']} $op 1");
                    $this->lvalueWrite($target, $new);
                    return '';
                }
                $old = $this->newTemp();
                $this->emit('=', $target['value'], '', $old, "$old = {$target['value']}");
                $op = $n->attr('op') === '++' ? '+' : '-';
                $new = $this->newTemp();
                $this->emit($op, $target['value'], '1', $new, "$new = {$target['value']} $op 1");
                $this->lvalueWrite($target, $new);
                return $old;
            }
            case 'Ternary': {
                $res = $this->newTemp(); $else = $this->newLabel(); $end = $this->newLabel();
                $c = $this->expr($n->children[0]);
                $this->emit('ifFalse', $c, '', $else, "ifFalse $c goto $else");
                $a = $this->expr($n->children[1]);
                $this->emit('=', $a, '', $res, "$res = $a");
                $this->jump($end);
                $this->label($else);
                $b = $this->expr($n->children[2]);
                $this->emit('=', $b, '', $res, "$res = $b");
                $this->label($end);
                return $res;
            }
            case 'Comma': $this->expr($n->children[0], true); return $this->expr($n->children[1], $discard);
            case 'Call': return $this->call($n, $discard);
            case 'Index': {
                $b = $this->expr($n->children[0]); $i = $this->expr($n->children[1]);
                $t = $this->newTemp();
                $this->emit('index', $b, $i, $t, "$t = {$b}[{$i}]");
                return $t;
            }
            case 'Member': {
                $o = $this->expr($n->children[0]);
                $t = $this->newTemp();
                $acc = $o . $n->attr('op') . $n->attr('name');
                $this->emit('member', $o, $n->attr('name'), $t, "$t = $acc");
                return $t;
            }
            case 'Cast': {
                $v = $this->expr($n->children[0]);
                $t = $this->newTemp();
                $this->emit('cast', $v, $n->attr('typeName'), $t, "$t = ({$n->attr('typeName')}) $v");
                return $t;
            }
            case 'New': {
                $t = $this->newTemp();
                $type = $n->attr('typeName');
                if ($n->attr('isArray')) {
                    $dims = [];
                    foreach ($n->children as $c) { if ($c->type === 'InitList') continue; $dims[] = $this->expr($c); }
                    $size = $dims ? implode(', ', $dims) : '?';
                    $this->emit('newarray', $type, $size, $t, "$t = newarray $type, $size");
                    foreach ($n->children as $c) if ($c->type === 'InitList') $this->initList($t, $c, []);
                } else {
                    $this->emit('new', $type, '', $t, "$t = new $type");
                    $args = array_map(fn($a) => $this->expr($a), $n->children);
                    foreach ($args as $a) $this->emit('param', $a, '', '', "param $a");
                    $c = count($args);
                    $this->emit('call', "$type.<init>", (string)$c, '', "call $type.<init>, $c");
                }
                return $t;
            }
            case 'Delete': {
                $v = $this->expr($n->children[0]);
                $this->emit('delete', $v, '', '', ($n->detail === '[]' ? 'delete[] ' : 'delete ') . $v);
                return '';
            }
            case 'Sizeof': {
                $t = $this->newTemp();
                $arg = $n->children ? $this->nodeText($n->children[0]) : $n->attr('typeName');
                $this->emit('sizeof', $arg, '', $t, "$t = sizeof $arg");
                return $t;
            }
            case 'InitList': {
                $t = $this->newTemp();
                $vals = array_map(fn($c) => $this->expr($c), $n->children);
                $this->emit('=', '{' . implode(', ', $vals) . '}', '', $t, "$t = {" . implode(', ', $vals) . '}');
                return $t;
            }
        }
        return '?';
    }

    private function binary(Node $n): string
    {
        $op = $n->attr('op');
        // C++ stream output / input chains
        if ($this->lang === 'cpp' && in_array($op, ['<<', '>>'], true)) {
            $chain = [$n->children[1]]; $left = $n->children[0];
            while ($left->type === 'Binary' && $left->attr('op') === $op) { array_unshift($chain, $left->children[1]); $left = $left->children[0]; }
            $head = $left->type === 'Ident' ? $left->attr('name') : '';
            $isOut = $op === '<<' && in_array($head, ['cout', 'std::cout', 'cerr', 'std::cerr', 'clog', 'std::clog'], true);
            $isIn = $op === '>>' && in_array($head, ['cin', 'std::cin'], true);
            if ($isOut || $isIn) {
                foreach ($chain as $item) {
                    if ($isOut) {
                        if ($item->type === 'Ident' && in_array($item->attr('name'), ['endl', 'std::endl'], true)) { $this->emit('println', '', '', '', 'println'); continue; }
                        $v = $this->expr($item);
                        $this->emit('print', $v, '', '', "print $v");
                    } else {
                        $v = $this->lvalueName($item);
                        $this->emit('read', $v, '', '', "read $v");
                    }
                }
                return $head;
            }
        }
        if ($op === '&&' || $op === '||') {
            $res = $this->newTemp(); $end = $this->newLabel();
            $l = $this->expr($n->children[0]);
            $this->emit('=', $l, '', $res, "$res = $l");
            $jmp = $op === '&&' ? 'ifFalse' : 'if';
            $this->emit($jmp, $res, '', $end, "$jmp $res goto $end");
            $r = $this->expr($n->children[1]);
            $this->emit('=', $r, '', $res, "$res = $r");
            $this->label($end);
            return $res;
        }
        $l = $this->expr($n->children[0]);
        $r = $this->expr($n->children[1]);
        $t = $this->newTemp();
        $this->emit($op, $l, $r, $t, "$t = $l $op $r");
        return $t;
    }

    private function unary(Node $n): string
    {
        $op = $n->attr('op');
        if ($op === '++' || $op === '--') {
            $target = $this->lvalueRead($n->children[0]);
            $new = $this->newTemp();
            $bin = $op === '++' ? '+' : '-';
            $this->emit($bin, $target['value'], '1', $new, "$new = {$target['value']} $bin 1");
            $this->lvalueWrite($target, $new);
            return $target['kind'] === 'var' ? $target['value'] : $new;
        }
        $v = $this->expr($n->children[0]);
        if ($op === '+') return $v;
        $t = $this->newTemp();
        $this->emit("u$op", $v, '', $t, "$t = $op$v");
        return $t;
    }

    private function assign(Node $n): string
    {
        $op = $n->attr('op');
        $lhs = $n->children[0];
        if ($op === '=') {
            $r = $this->expr($n->children[1]);
            $target = $this->lvalue($lhs);
            $this->lvalueWrite($target, $r);
            return $target['kind'] === 'var' ? $target['value'] : $r;
        }
        $bin = substr($op, 0, -1);
        $target = $this->lvalueRead($lhs);
        $r = $this->expr($n->children[1]);
        $t = $this->newTemp();
        $this->emit($bin, $target['value'], $r, $t, "$t = {$target['value']} $bin $r");
        $this->lvalueWrite($target, $t);
        return $target['kind'] === 'var' ? $target['value'] : $t;
    }

    /** Resolve an assignable location without reading it. */
    private function lvalue(Node $n): array
    {
        switch ($n->type) {
            case 'Ident': return ['kind' => 'var', 'name' => $n->attr('name'), 'value' => $n->attr('name')];
            case 'Index': {
                $b = $this->expr($n->children[0]); $i = $this->expr($n->children[1]);
                return ['kind' => 'index', 'name' => "{$b}[{$i}]", 'value' => null];
            }
            case 'Member': {
                $o = $this->expr($n->children[0]);
                return ['kind' => 'member', 'name' => $o . $n->attr('op') . $n->attr('name'), 'value' => null];
            }
            case 'Unary':
                if ($n->attr('op') === '*') { $p = $this->expr($n->children[0]); return ['kind' => 'deref', 'name' => "*$p", 'value' => null]; }
        }
        return ['kind' => 'var', 'name' => $this->nodeText($n), 'value' => $this->nodeText($n)];
    }

    /** Resolve an assignable location and load its current value into 'value'. */
    private function lvalueRead(Node $n): array
    {
        $t = $this->lvalue($n);
        if ($t['kind'] !== 'var') {
            $tmp = $this->newTemp();
            $this->emit($t['kind'] === 'index' ? 'index' : 'load', $t['name'], '', $tmp, "$tmp = {$t['name']}");
            $t['value'] = $tmp;
        }
        return $t;
    }

    private function lvalueWrite(array $target, string $value): void
    {
        $op = $target['kind'] === 'var' ? '=' : ($target['kind'] === 'index' ? '[]=' : 'store');
        $this->emit($op, $value, '', $target['name'], "{$target['name']} = $value");
    }

    private function lvalueName(Node $n): string
    {
        $t = $this->lvalue($n);
        return $t['name'];
    }

    private function call(Node $n, bool $discard): string
    {
        $callee = $n->children[0];
        $args = array_slice($n->children, 1);
        $calleeText = $this->nodeText($callee);

        // Java console output
        if ($this->lang === 'java' && $callee->type === 'Member' && preg_match('/^System\.(out|err)$/', $this->nodeText($callee->children[0]))) {
            $m = $callee->attr('name');
            if (in_array($m, ['println', 'print'], true)) {
                if ($args) { $v = $this->expr($args[0]); $this->emit($m, $v, '', '', "$m $v"); }
                else $this->emit($m, '', '', '', $m);
                return '';
            }
            if ($m === 'printf' || $m === 'format') {
                $vals = array_map(fn($a) => $this->expr($a), $args);
                foreach ($vals as $v) $this->emit('param', $v, '', '', "param $v");
                $this->emit('call', 'printf', (string)count($vals), '', 'call printf, ' . count($vals));
                return '';
            }
        }
        $vals = [];
        if ($callee->type === 'Member') { $recv = $this->expr($callee->children[0]); $calleeText = $recv . $callee->attr('op') . $callee->attr('name'); }
        foreach ($args as $a) $vals[] = $this->expr($a);
        foreach ($vals as $v) $this->emit('param', $v, '', '', "param $v");
        $c = count($vals);
        if ($discard) {
            $this->emit('call', $calleeText, (string)$c, '', "call $calleeText, $c");
            return '';
        }
        $t = $this->newTemp();
        $this->emit('call', $calleeText, (string)$c, $t, "$t = call $calleeText, $c");
        return $t;
    }
}
