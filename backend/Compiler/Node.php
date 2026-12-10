<?php
/**
 * Node - one vertex of the Abstract Syntax Tree.
 *
 *  type     : construct name (Program, FunctionDecl, If, Binary, Ident ...)
 *  line     : source line where the construct starts
 *  detail   : short text shown next to the type in the tree view (operator, name ...)
 *  attrs    : semantic payload used by later phases (names, types, operators ...)
 *  children : ordered sub-nodes (the order per node type is documented in Parser.php)
 */
class Node
{
    public string $type;
    public int $line;
    public string $detail;
    public array $attrs;
    /** @var Node[] */
    public array $children;

    public function __construct(string $type, int $line, string $detail = '', array $attrs = [], array $children = [])
    {
        $this->type = $type;
        $this->line = $line;
        $this->detail = $detail;
        $this->attrs = $attrs;
        $this->children = $children;
    }

    public function attr(string $key, $default = null)
    {
        return $this->attrs[$key] ?? $default;
    }

    public function child(int $i): ?Node
    {
        return $this->children[$i] ?? null;
    }

    public function label(): string
    {
        return $this->detail === '' ? $this->type : $this->type . ' ' . $this->detail;
    }

    /** Plain array form for JSON / the UI tree view. */
    public function toArray(): array
    {
        return [
            'label'    => $this->label(),
            'type'     => $this->type,
            'line'     => $this->line,
            'children' => array_map(fn(Node $c) => $c->toArray(), $this->children),
        ];
    }

    /** Indented text rendering of the tree. */
    public function toText(int $depth = 0): string
    {
        $out = str_repeat('  ', $depth) . $this->label() . '  [line ' . $this->line . "]\n";
        foreach ($this->children as $c) $out .= $c->toText($depth + 1);
        return $out;
    }

    public function count(): int
    {
        $n = 1;
        foreach ($this->children as $c) $n += $c->count();
        return $n;
    }
}
