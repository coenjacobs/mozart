<?php

namespace CoenJacobs\Mozart\Autoload;

use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Exceptions\FileOperationException;
use League\Flysystem\WhitespacePathNormalizer;

/**
 * Protect autoload.files destinations from later copies and autoloader generation.
 */
final class DeclaredFileGuard
{
    /** @var array<string, true> Real paths declared by included packages. */
    private array $declaredSources = [];

    /** @var array<string, string> Last successful source real path by normalized destination. */
    private array $sourcesByTarget = [];

    private WhitespacePathNormalizer $normalizer;

    /**
     * Compare destinations using the same path rules as Flysystem's copy operation.
     */
    public function __construct(private Mozart $config)
    {
        $this->normalizer = new WhitespacePathNormalizer();
    }

    /**
     * Register declared sources before any autoloader starts copying files.
     */
    public function indexPackage(Package $package): void
    {
        foreach ($package->getAutoloaders() as $autoloader) {
            if (!$autoloader instanceof Files) {
                continue;
            }

            foreach ($this->declaredFilePaths($autoloader) as $path) {
                if ($path !== false) {
                    $this->declaredSources[$path] = true;
                }
            }
        }
    }

    /** @return iterable<string, string|false> Real paths keyed by normalized declaration. */
    public function declaredFilePaths(Files $autoloader): iterable
    {
        $package = $autoloader->getPackage();
        $sourceDir = $this->config->getWorkingDir() . 'vendor/' . $package->getDirectoryName() . '/';

        foreach ($autoloader->getDeclaredFiles() as $file) {
            yield $file => realpath($sourceDir . $file);
        }
    }

    /**
     * Check both copy orders and return the normalized destination for recording after success.
     */
    public function checkDestination(string $source, string $target): string
    {
        $destination = $this->normalizer->normalizePath($target);
        $previous = $this->sourcesByTarget[$destination] ?? null;
        $declared = isset($this->declaredSources[$source]);
        if ($previous !== null && ($declared || isset($this->declaredSources[$previous]))) {
            throw new FileOperationException(
                "Conflicting autoload.files destination '{$destination}' for '{$previous}' and '{$source}'."
            );
        }

        if ($declared && $this->config->getGenerateAutoloader() && $this->isReserved($destination)) {
            throw new FileOperationException(
                "The autoload.files entry '{$source}' targets '{$destination}', reserved for the generated autoloader."
            );
        }

        return $destination;
    }

    /**
     * Remember the source that now occupies this normalized destination.
     */
    public function recordCopy(string $source, string $destination): void
    {
        $this->sourcesByTarget[$destination] = $source;
    }

    private function isReserved(string $destination): bool
    {
        // Generation needs autoload.php as a file and removes the entire composer directory.
        foreach (['autoload.php', 'composer'] as $name) {
            $reserved = $this->normalizer->normalizePath($this->config->getDepDirectory() . $name);
            if ($destination === $reserved || str_starts_with($destination, $reserved . '/')) {
                return true;
            }
        }

        return false;
    }
}
