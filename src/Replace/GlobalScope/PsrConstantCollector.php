<?php

namespace CoenJacobs\Mozart\Replace\GlobalScope;

use CoenJacobs\Mozart\PhpSymbols\BuiltInSymbolsInterface;
use CoenJacobs\Mozart\Replace\Support\DefineNameTrait;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;

/**
 * Collect literal defines without rewriting them until all namespace shadows are known.
 */
final class PsrConstantCollector extends NodeVisitorAbstract
{
    use DefineNameTrait;

    /** @var array<string, array<string, string>> Renames by possible namespace-local define function. */
    private array $candidates = [];

    /** @var array<string, true> */
    private array $functions = [];

    /** @var array<string, true> */
    private array $constants = [];

    /**
     * Use the same prefix and built-in exclusions as global declarations.
     */
    public function __construct(private string $prefix, private BuiltInSymbolsInterface $builtIns)
    {
    }

    /**
     * NameResolver supplies the fully qualified declarations and possible local fallback names.
     */
    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Function_) {
            $this->functions[strtolower((string) $node->namespacedName)] = true;
        } elseif ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $constant) {
                $this->constants[(string) $constant->namespacedName] = true;
            }
        } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
            $this->collectDefine($node, $node->name);
        }
        return null;
    }

    private function collectDefine(FuncCall $call, Name $name): void
    {
        $resolved = $name->getAttribute('resolvedName', $name);
        if (strtolower((string) $resolved) !== 'define') {
            return;
        }

        $literal = $this->literalDefineName($call);
        if ($literal === null || $this->builtIns->isBuiltInConstant($literal->value)) {
            return;
        }

        $constant = $literal->value;
        if (str_contains($constant, '\\')) {
            $this->constants[$constant] = true;
            return;
        }

        $fallback = strtolower((string) $name->getAttribute('namespacedName'));
        $this->candidates[$fallback][$constant] = $this->prefix . $constant;
    }

    /**
     * @return array<string, string> Global declarations, excluding calls to local define functions.
     */
    public function replacements(): array
    {
        $map = [];
        foreach (array_diff_key($this->candidates, $this->functions) as $names) {
            $map += $names;
        }
        return $map;
    }

    /**
     * Check whether a fetch resolves to an imported or namespace-local constant.
     */
    public function isLocalConstant(Name $name): bool
    {
        $resolved = $name->getAttribute('resolvedName');
        return ($resolved !== null && (string) $resolved !== (string) $name)
            || isset($this->constants[(string) $name->getAttribute('namespacedName')]);
    }

    /**
     * Resolve only the built-ins that accept literal constant names.
     */
    public function resolveFunction(Name $name): string
    {
        $original = $name->toLowerString();
        $resolved = strtolower((string) $name->getAttribute('resolvedName', $name));
        $builtins = ['define', 'defined', 'constant'];
        if (!in_array($resolved, $builtins, true) && !in_array($original, $builtins, true)) {
            return $original;
        }

        $fallback = strtolower((string) $name->getAttribute('namespacedName'));
        return isset($this->functions[$fallback]) ? $fallback : $resolved;
    }
}
