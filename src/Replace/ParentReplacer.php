<?php

namespace CoenJacobs\Mozart\Replace;

use CoenJacobs\Mozart\Composer\Autoload\Autoloader;
use CoenJacobs\Mozart\Composer\Autoload\NamespaceAutoloader;
use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\FilesHandler;
use CoenJacobs\Mozart\Replace\GlobalScope\NameReplacer;

class ParentReplacer
{
    protected Mozart $config;

    protected FilesHandler $files;

    protected Replacer $replacer;

    /** @var array<string,string> */
    protected array $replacedClasses = [];

    /** @var array<string,string> */
    protected array $replacedConstants = [];

    /** @var array<string,string> */
    protected array $replacedFunctions = [];

    protected ParentFilesAutoloaderNamespacePropagator $namespacePropagator;

    /** @var array<string, true> Destinations already updated with the complete global rename maps. */
    private array $updatedReferences = [];

    public function __construct(Mozart $config, Replacer $replacer)
    {
        $this->config = $config;
        $this->files = new FilesHandler($config);
        $this->replacer = $replacer;
        $this->namespacePropagator = new ParentFilesAutoloaderNamespacePropagator(
            $config,
            $this->files,
            $replacer->fileTargets
        );
    }

    /**
     * @param array<string,string> $replacedClasses
     */
    public function setReplacedClasses(array $replacedClasses): void
    {
        $this->replacedClasses = $replacedClasses;
        $this->updatedReferences = [];
    }

    /**
     * @param array<string,string> $replacedConstants
     */
    public function setReplacedConstants(array $replacedConstants): void
    {
        $this->replacedConstants = $replacedConstants;
        $this->updatedReferences = [];
    }

    /**
     * @param array<string,string> $replacedFunctions
     */
    public function setReplacedFunctions(array $replacedFunctions): void
    {
        $this->replacedFunctions = $replacedFunctions;
        $this->updatedReferences = [];
    }

    /**
     * Replaces all occurrences of previously replaced global-scope symbols
     * in the provided directory. This ensures that each package has its parent
     * package's symbols also replaced in its own files.
     *
     * Uses AST-based replacement to properly handle PHP syntax and avoid
     * incorrectly replacing names in string literals or comments.
     */
    public function replaceParentClassesInDirectory(string $directory): void
    {
        $this->replaceParentClassesWithReplacerInDirectory($directory, $this->createNameReplacer());
    }

    /**
     * PSR-only packages may have neither files entries nor a shared classmap directory.
     * Apply just the PSR constants to copies not already visited by the complete maps.
     */
    public function replacePsrConstants(): void
    {
        $collector = $this->replacer->psrConstants;
        $constants = $collector->replacements();
        if (!$constants) {
            return;
        }

        $replacer = new NameReplacer([], $constants, [], $collector);
        foreach ($this->replacer->getPsrFiles() as $file) {
            $this->replaceParentClassesInFile($file, $replacer);
        }
    }

    /**
     * Replace pass-2 global-scope symbols across all PHP files in a directory.
     */
    private function replaceParentClassesWithReplacerInDirectory(string $directory, NameReplacer $replacer): void
    {
        $directory = trim($directory, '/');

        if (!$replacer->hasReplacements() || !is_dir($directory)) {
            return;
        }

        $files = $this->files->getFilesFromPath($directory);

        foreach ($files as $file) {
            $targetFile = $file->getPathName();

            if (str_ends_with($targetFile, '.php')) {
                $this->replaceParentClassesInFile($targetFile, $replacer);
            }
        }
    }

    /**
     * Replace everything in parent package, based on the dependency package.
     * This is done to ensure that package A (which requires package B), is also
     * updated with the replacements being made in package B.
     */
    public function replaceParentPackage(Package $package, Package $parent): void
    {
        if ($this->config->isExcludedPackage($package)) {
            return;
        }

        $this->replacePackageReferences($package, $parent, $package->getAutoloaders());
    }

    /**
     * @param Autoloader[] $directoryAutoloaders
     */
    private function replacePackageReferences(Package $package, Package $parent, array $directoryAutoloaders): void
    {
        $replacer = $this->createNameReplacer();
        foreach ($parent->getAutoloaders() as $parentAutoloader) {
            if ($parentAutoloader instanceof Files) {
                $this->replaceParentFilesPackage($package, $parentAutoloader, $replacer);
                continue;
            }

            $directory = $this->getParentAutoloaderDirectory($parent, $parentAutoloader);
            foreach ($directoryAutoloaders as $autoloader) {
                $this->replaceChildAutoloaderInDirectory($autoloader, $directory, $replacer);
            }
        }
    }

    /**
     * Replace pass-2 global-scope symbols in a single file.
     */
    private function replaceParentClassesInFile(string $targetFile, NameReplacer $replacer): void
    {
        $targetFile = $this->toRelativePath($targetFile);
        $destination = realpath($this->config->getWorkingDir() . $targetFile);
        if ($destination === false || isset($this->updatedReferences[$destination])) {
            return;
        }

        $contents = $this->files->tryReadFile($targetFile);
        if ($contents === null) {
            return;
        }

        $modifiedContents = $replacer->replace($contents);
        $this->updatedReferences[$destination] = true;

        if ($modifiedContents !== $contents) {
            $this->files->writeFile($targetFile, $modifiedContents);
        }
    }

    /**
     * Replace parent files-autoloader targets using the same resolved paths as the mover.
     */
    private function replaceParentFilesPackage(Package $package, Files $parentAutoloader, NameReplacer $replacer): void
    {
        $files = array_keys($this->replacer->fileTargets->forAutoloader($parentAutoloader));

        foreach ($files as $targetFile) {
            foreach ($package->getAutoloaders() as $autoloader) {
                if ($autoloader instanceof NamespaceAutoloader) {
                    $this->replacer->replaceInFile($targetFile, $autoloader);
                } elseif ($autoloader instanceof Files) {
                    $this->namespacePropagator->replaceInFile($targetFile, $autoloader);
                }
            }

            $this->replaceParentClassesInFile($targetFile, $replacer);
        }
    }

    /**
     * Replace a child autoloader against a parent directory target.
     */
    private function replaceChildAutoloaderInDirectory(
        Autoloader $autoloader,
        string $directory,
        NameReplacer $replacer
    ): void {
        if ($autoloader instanceof NamespaceAutoloader) {
            $this->replacer->replaceInDirectory($autoloader, $directory);
            return;
        }

        if ($autoloader instanceof Files) {
            $this->namespacePropagator->replaceInDirectory($directory, $autoloader);
        }

        $this->replaceParentClassesWithReplacerInDirectory($this->toRelativePath($directory), $replacer);
    }

    /**
     * Build the absolute directory target for a parent autoloader.
     */
    private function getParentAutoloaderDirectory(Package $parent, Autoloader $parentAutoloader): string
    {
        if ($parentAutoloader instanceof NamespaceAutoloader) {
            $namespace = str_replace('\\', DIRECTORY_SEPARATOR, $parentAutoloader->namespace);

            return $this->config->getWorkingDir()
                . $this->config->getDepDirectory()
                . $namespace
                . DIRECTORY_SEPARATOR;
        }

        return $this->config->getWorkingDir()
            . $this->config->getClassmapDirectory()
            . $parent->getDirectoryName();
    }

    /**
     * Build the global symbol replacer for pass-2 parent replacement.
     */
    private function createNameReplacer(): NameReplacer
    {
        return new NameReplacer(
            $this->replacedClasses,
            $this->replacedConstants,
            $this->replacedFunctions,
            $this->replacer->psrConstants
        );
    }

    /**
     * Convert an absolute working-dir path to a relative Mozart target path.
     */
    private function toRelativePath(string $path): string
    {
        return str_replace($this->config->getWorkingDir(), '', $path);
    }

    /**
     * Get an array containing all the dependencies and dependencies.
     *
     * @param Package   $package
     * @param Package[] $dependencies
     * @param array<string,bool> $visited
     * @return Package[]
     */
    private function getAllDependenciesOfPackage(
        Package $package,
        array $dependencies = [],
        array &$visited = []
    ): array {
        if (empty($package->getDependencies())) {
            return $dependencies;
        }

        foreach ($package->getDependencies() as $dependency) {
            $name = $dependency->getName();
            if (isset($visited[$name])) {
                continue;
            }
            $visited[$name] = true;
            $dependencies[] = $dependency;
            $dependencies = $this->getAllDependenciesOfPackage($dependency, $dependencies, $visited);
        }

        return $dependencies;
    }

    /**
     * @param Package[] $packages
     */
    public function replaceParentInTree(array $packages): void
    {
        $visited = [];
        $this->replaceParentInTreeOnce($packages, $visited);
    }

    /**
     * @param Package[] $packages
     * @param array<string,bool> $visited
     */
    private function replaceParentInTreeOnce(array $packages, array &$visited): void
    {
        foreach ($packages as $package) {
            $name = $package->getName();

            if (isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;

            if ($this->config->isExcludedPackage($package)) {
                continue;
            }

            // Helpers can call each other and be called from the package's own directories.
            foreach ($package->getAutoloaders() as $autoloader) {
                if ($autoloader instanceof Files && $this->replacer->fileTargets->forAutoloader($autoloader)) {
                    $this->replacePackageReferences($package, $package, [$autoloader]);
                }
            }

            // Seed with the package itself so a cycle doesn't list it as its own dependency.
            $seen = [$name => true];
            $dependencies = $this->getAllDependenciesOfPackage($package, [], $seen);

            foreach ($dependencies as $dependency) {
                $this->replaceParentPackage($dependency, $package);
            }

            $this->replaceParentInTreeOnce($package->getDependencies(), $visited);
        }
    }
}
