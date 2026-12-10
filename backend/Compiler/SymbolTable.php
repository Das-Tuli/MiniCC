<?php
/**
 * SymbolTable - stack of nested scopes.
 *
 * Every declaration is also appended to a flat history (shown in the UI) together with the
 * scope path it lived in. When a scope closes, its names are remembered so that a later use of
 * such a name can be reported as a *scope violation* rather than a plain "undeclared" error.
 */
class SymbolTable
{
    private array $stack = [];
    private array $rows = [];
    private array $closed = [];
    private int $nextId = 0;

    public function __construct()
    {
        $this->enter('global', 'global', 1);
    }

    public function enter(string $label, string $kind = 'block', int $line = 0): void
    {
        $this->stack[] = ['id' => $this->nextId++, 'label' => $label, 'kind' => $kind, 'line' => $line, 'symbols' => []];
    }

    public function exit(): void
    {
        $scope = array_pop($this->stack);
        if ($scope === null || $scope['kind'] === 'global') { if ($scope) $this->stack[] = $scope; return; }
        foreach ($scope['symbols'] as $name => $sym) {
            if (in_array($sym['kind'], ['variable', 'parameter'], true)) $this->closed[$name] = ['line' => $sym['line'], 'scope' => $scope['label']];
        }
    }

    public function depth(): int { return count($this->stack); }

    public function path(): string
    {
        return implode(' > ', array_map(fn($s) => $s['label'], $this->stack));
    }

    public function currentLabel(): string { return end($this->stack)['label']; }

    /** @return array|null the previous symbol when the name is already declared in the current scope */
    public function declare(string $name, string $type, string $kind, int $line, array $extra = []): ?array
    {
        $top = count($this->stack) - 1;
        if (isset($this->stack[$top]['symbols'][$name]) && !($extra['allowRedeclare'] ?? false)) {
            return $this->stack[$top]['symbols'][$name];
        }
        $sym = array_merge(['name' => $name, 'type' => $type, 'kind' => $kind, 'line' => $line, 'scope' => $this->path(), 'const' => false], $extra);
        $this->stack[$top]['symbols'][$name] = $sym;
        $this->rows[] = $sym;
        unset($this->closed[$name]);
        return null;
    }

    public function lookup(string $name): ?array
    {
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if (isset($this->stack[$i]['symbols'][$name])) return $this->stack[$i]['symbols'][$name];
        }
        return null;
    }

    /** Find a declaration visible from the current scope up to (and including) the nearest enclosing function scope. */
    public function lookupLocal(string $name): ?array
    {
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if (isset($this->stack[$i]['symbols'][$name])) return $this->stack[$i]['symbols'][$name];
            if ($this->stack[$i]['kind'] === 'function') break;
        }
        return null;
    }

    public function closedScopeInfo(string $name): ?array
    {
        return $this->closed[$name] ?? null;
    }

    public function rows(): array
    {
        return array_map(fn($r) => [
            'name' => $r['name'], 'type' => $r['type'], 'kind' => $r['kind'], 'scope' => $r['scope'], 'line' => $r['line'],
        ], $this->rows);
    }
}
