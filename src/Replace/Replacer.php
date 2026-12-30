<?php

namespace CoenJacobs\Mozart\Replace;

use CoenJacobs\Mozart\Composer\Autoload\Autoloader;
use CoenJacobs\Mozart\Composer\Autoload\NamespaceAutoloader;
use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\FilesHandler;
use CoenJacobs\Mozart\PhpSymbols\BuiltInSymbolsInterface;
use CoenJacobs\Mozart\Replace\GlobalScope\GlobalScopeReplacer;
use CoenJacobs\Mozart\Replace\GlobalScope\PsrConstantCollector;
use CoenJacobs\Mozart\Replace\Namespace\NamespaceReplacer;

class Replacer
{
    protected Mozart $config;

    /** @var array<string,string> */
    protected array $replacedClasses = [];

    /** @var array<string,string> */
    protected array $replacedConstants = [];

    /** @var array<string,string> */
    protected array $replacedFunctions = [];

    /** @var array<string,bool> */
    protected array $visitedPackages = [];

    protected FilesHandler $files;

    protected BuiltInSymbolsInterface $builtInSymbols;

    public readonly FilesAutoloaderTargets $fileTargets;

    public readonly PsrConstantCollector $psrConstants;

    /** @var array<string, true> */
    private array $psrFiles = [];

    /** @var array<string, true> Destinations already visited by the global declaration pass. */
    private array $renamedFiles = [];

    /**
     * @param array<string, array<string, string>>|null $declaredFileTargets Copied declarations from Mover.
     */
    public function __construct(
        Mozart $config,
        BuiltInSymbolsInterface $builtInSymbols,
        ?array $declaredFileTargets = null
    ) {
        $this->config         = $config;
        $this->files          = new FilesHandler($config);
        $this->builtInSymbols = $builtInSymbols;
        $this->psrConstants   = new PsrConstantCollector($config->getConstantPrefix(), $builtInSymbols);
        $this->fileTargets    = new FilesAutoloaderTargets($this->files, $declaredFileTargets);
    }

    /**
     * @param Package[] $packages
     */
    public function replacePackages(array $packages): void
    {
        foreach ($packages as $package) {
            $name = $package->getName();

            if (isset($this->visitedPackages[$name])) {
                continue;
            }

            $this->visitedPackages[$name] = true;

            $this->replacePackages($package->getDependencies());
            $this->replacePackage($package);
        }
    }

    /**
     * Replace all autoloaders for a given package.
     */
    public function replacePackage(Package $package): void
    {
        foreach ($package->getAutoloaders() as $autoloader) {
            $this->replacePackageByAutoloader($package, $autoloader);
        }
    }

    /**
     * Replace namespace or classmap references in a single PHP file.
     */
    public function replaceInFile(string $targetFile, Autoloader $autoloader): void
    {
        $this->replaceWith($targetFile, $this->getReplacerByAutoloader($autoloader));
    }

    private function replaceWith(string $targetFile, AutoloadReplacer $replacer): void
    {
        $targetFile = str_replace($this->config->getWorkingDir(), '', $targetFile);

        // Only deduplicate global declarations. Namespace passes may still need to update the same copy.
        $destination = realpath($this->config->getWorkingDir() . $targetFile);
        if ($destination === false) {
            return;
        }
        if ($replacer instanceof GlobalScopeReplacer && isset($this->renamedFiles[$destination])) {
            return;
        }

        $contents = $this->files->tryReadFile($targetFile);

        if (empty($contents)) {
            return;
        }

        $contents = $replacer->replace($contents);

        if ($replacer instanceof GlobalScopeReplacer) {
            $this->renamedFiles[$destination] = true;
            $this->replacedClasses = array_merge($this->replacedClasses, $replacer->getReplacedClasses());
            $this->replacedConstants = array_merge(
                $this->replacedConstants,
                $replacer->getReplacedConstants()
            );
            $this->replacedFunctions = array_merge(
                $this->replacedFunctions,
                $replacer->getReplacedFunctions()
            );
        }

        $this->files->writeFile($targetFile, $contents);
    }

    /**
     * Create the appropriate replacer for an autoloader type.
     */
    public function getReplacerByAutoloader(Autoloader $autoloader): AutoloadReplacer
    {
        if ($autoloader instanceof NamespaceAutoloader) {
            $replacer = new NamespaceReplacer($this->config->getDependencyNamespace());
            $replacer->setAutoloader($autoloader);
            return $replacer;
        }

        $replacer = new GlobalScopeReplacer(
            $this->config->getClassmapPrefix(),
            $this->builtInSymbols,
            $this->config->getConstantPrefix(),
            $this->config->getFunctionsPrefix()
        );
        $replacer->setAutoloader($autoloader);
        return $replacer;
    }

    /**
     * Fetches the files or directories to perform a replace action on, based
     * on the provided autoloader, for the provided package.
     */
    public function replacePackageByAutoloader(Package $package, Autoloader $autoloader): void
    {
        if ($this->config->isExcludedPackage($package)) {
            return;
        }

        if ($autoloader instanceof Files) {
            $this->replaceFilesAutoloader($autoloader);
            return;
        }

        $directory = $autoloader instanceof NamespaceAutoloader
            ? $this->config->getDepDirectory() . str_replace('\\', DIRECTORY_SEPARATOR, $autoloader->getNamespace())
            : $this->config->getClassmapDirectory() . $package->getDirectoryName();
        $this->replaceInDirectory($autoloader, $this->config->getWorkingDir() . $directory, $this->psrConstants);
    }

    /**
     * A declared file may contain both named and global namespace blocks.
     */
    protected function replaceFilesAutoloader(Files $autoloader): void
    {
        foreach ($this->fileTargets->forAutoloader($autoloader) as $target => $scopes) {
            foreach ($scopes as $namespace) {
                if ($namespace === null) {
                    $this->replaceInFile($target, $autoloader);
                    continue;
                }

                $replacer = new NamespaceReplacer($this->config->getDependencyNamespace());
                $replacer->setSearchNamespace($namespace);
                $replacer->setAutoloader($autoloader);
                $this->replaceWith($target, $replacer);
            }
        }
    }

    /**
     * Replace namespace references or global declarations in the PHP files within a directory.
     */
    public function replaceInDirectory(
        Autoloader $autoloader,
        string $directory,
        ?PsrConstantCollector $collector = null
    ): void {
        if (!is_dir($directory)) {
            return;
        }

        // Only collect declarations on the package's own pass, never during parent propagation.
        $namespaceReplacer = null;
        if ($collector !== null && $autoloader instanceof NamespaceAutoloader) {
            $namespaceReplacer = new NamespaceReplacer($this->config->getDependencyNamespace(), $collector);
            $namespaceReplacer->setAutoloader($autoloader);
        }

        $files = $this->files->getFilesFromPath($directory);

        foreach ($files as $file) {
            $targetFile = $file->getPathName();

            if (!str_ends_with($targetFile, '.php')) {
                continue;
            }

            if ($namespaceReplacer !== null) {
                $this->psrFiles[$targetFile] = true;
                $this->replaceWith($targetFile, $namespaceReplacer);
                continue;
            }

            $this->replaceInFile($targetFile, $autoloader);
        }
    }

    /**
     * @return array<string,string>
     */
    public function getReplacedClasses(): array
    {
        return $this->replacedClasses;
    }

    /**
     * @return array<string,string>
     */
    public function getReplacedConstants(): array
    {
        return $this->replacedConstants + $this->psrConstants->replacements();
    }

    /**
     * @return string[] PSR destinations that may still need constant replacement.
     */
    public function getPsrFiles(): array
    {
        return array_keys($this->psrFiles);
    }

    /**
     * @return array<string,string>
     */
    public function getReplacedFunctions(): array
    {
        return $this->replacedFunctions;
    }
}
