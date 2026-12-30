<?php

namespace CoenJacobs\Mozart\Replace;

use CoenJacobs\Mozart\Autoload\PathHelper;
use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\FilesHandler;
use CoenJacobs\Mozart\Replace\Support\AstUtils;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;

/**
 * Resolve the copied files and their original namespaces once for both replacement passes.
 */
final class FilesAutoloaderTargets
{
    private PathHelper $paths;
    private AstUtils $parser;

    /** @var array<string, array<string, list<string|null>>> */
    private array $targets = [];

    /**
     * @param array<string, array<string, string>>|null $declarations Copied declarations from Mover.
     */
    public function __construct(private FilesHandler $files, private ?array $declarations)
    {
        $this->paths = new PathHelper();
        $this->parser = new AstUtils();
    }

    /**
     * @return array<string, list<string|null>> Original scopes keyed by PHP destination.
     */
    public function forAutoloader(Files $autoloader): array
    {
        $package = $autoloader->getPackage();
        $name = $package->getName();
        if (isset($this->targets[$name])) {
            return $this->targets[$name];
        }

        $targets = [];
        if ($this->declarations === null) {
            // Callers using Replacer without a Mover can still resolve standalone files.
            foreach ($autoloader->getFiles($this->files) as $file) {
                $target = $autoloader->getTargetFilePath($file);
                if (str_ends_with($target, '.php')) {
                    $targets[$target] = [$autoloader->getDetectedNamespace($file)];
                }
            }
        }

        $sourceDir = 'vendor/' . $package->getDirectoryName() . '/';
        foreach ($this->declarations[$name] ?? [] as $source => $target) {
            $this->collect($sourceDir . $source, $target, $targets);
        }

        return $this->targets[$name] = $targets;
    }

    /**
     * Read the source because PSR replacement may already have prefixed the copy.
     *
     * @param array<string, list<string|null>> $targets
     */
    private function collect(string $source, string $target, array &$targets): void
    {
        $target = $this->paths->normalizePackagePath($target);
        if (!str_ends_with($target, '.php') || array_key_exists($target, $targets)) {
            return;
        }

        $ast = $this->parser->parseCode($this->files->readFile($source)) ?? [];
        $finder = new NodeFinder();
        $scopes = [];
        foreach ($finder->findInstanceOf($ast, Namespace_::class) as $namespace) {
            $scopes[] = $namespace->name?->toString();
        }
        $targets[$target] = $scopes ?: [null];

        // A bootstrap can delegate its guarded declarations to a PHP-version-specific sibling.
        foreach ($finder->findInstanceOf($ast, Include_::class) as $include) {
            $suffix = $this->relativeInclude($include);
            if ($suffix === null) {
                continue;
            }

            $includedSource = dirname($source) . $suffix;
            $includedTarget = dirname($target) . $suffix;
            if ($this->hasSibling($includedSource) && $this->hasSibling($includedTarget)) {
                $this->collect($includedSource, $includedTarget, $targets);
            }
        }
    }

    private function hasSibling(string $path): bool
    {
        $fullPath = $this->files->getConfig()->getWorkingDir() . $path;

        return is_file($fullPath) && !is_link($fullPath);
    }

    /**
     * Follow only literal __DIR__ concatenations within the bootstrap directory.
     */
    private function relativeInclude(Include_ $include): ?string
    {
        $expr = $include->expr;
        if (!$expr instanceof Concat || !$expr->left instanceof Dir || !$expr->right instanceof String_) {
            return null;
        }

        $suffix = $this->paths->normalizePackagePath($expr->right->value);
        return preg_match('~^/[\w.-]+\.php$~D', $suffix) ? $suffix : null;
    }
}
