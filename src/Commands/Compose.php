<?php

namespace CoenJacobs\Mozart\Commands;

use CoenJacobs\Mozart\Autoload\AutoloaderGenerator;
use CoenJacobs\Mozart\Composer\InstalledPackageDependencyGraph;
use CoenJacobs\Mozart\Config\ConfigDefaultsResolver;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Exceptions\ConfigurationException;
use CoenJacobs\Mozart\Mover;
use CoenJacobs\Mozart\PackageFactory;
use CoenJacobs\Mozart\PackageFinder;
use CoenJacobs\Mozart\PhpSymbols\BuiltInSymbols;
use CoenJacobs\Mozart\Replace\ParentReplacer;
use CoenJacobs\Mozart\Replace\Replacer;

class Compose
{
    private string $workingDir;

    public function __construct(string $workingDir)
    {
        $this->workingDir = $workingDir;
    }

    /**
     * Main logic of the moving and replacing of the files, that form the basic
     * functionality of Mozart. Finds and loads the main package, from which
     * the Mozart configuration is read. Then the dependencies that need to be
     * transformed by Mozart are detected and sent to the respective handlers.
     */
    public function execute(): void
    {
        $composerFile = $this->workingDir . DIRECTORY_SEPARATOR . 'composer.json';

        $factory = new PackageFactory();
        $package = $factory->createPackage($composerFile);

        $config = $factory->resolveConfig($package);
        (new ConfigDefaultsResolver())->apply($config, $package);

        if (! $config->isValidMozartConfig()) {
            $missing = $config->getMissingConfigFields();
            throw new ConfigurationException(
                'Mozart configuration is incomplete. Could not determine: '
                . implode(', ', $missing) . '. Set these explicitly in extra.mozart.'
            );
        }

        $config->setWorkingDir($this->workingDir);

        $finder = new PackageFinder();
        $finder->setConfig($config);

        // Determine which packages to process based on config
        $packagesToProcess = $config->getPackages();
        if (!empty($packagesToProcess)) {
            // Only process the specified packages (and their dependencies)
            $packages = $finder->getPackagesBySlugs($packagesToProcess);
            $packages = $finder->findPackages($packages);
        }

        // If no packages specified, use all dependencies from root package
        if (empty($packagesToProcess)) {
            $package->loadDependencies($finder);
            $packages = $finder->findPackages($package->getDependencies());
        }

        $mover = new Mover($config);
        $builtInSymbols = new BuiltInSymbols();

        $mover->deleteTargetDirs($packages);
        $mover->movePackages($packages);

        $replacer = new Replacer($config, $builtInSymbols, $mover->getDeclaredFileTargets());
        $replacer->replacePackages($packages);

        $parentReplacer = new ParentReplacer($config, $replacer);
        $parentReplacer->setReplacedClasses($replacer->getReplacedClasses());
        $parentReplacer->setReplacedConstants($replacer->getReplacedConstants());
        $parentReplacer->setReplacedFunctions($replacer->getReplacedFunctions());
        $parentReplacer->replaceParentInTree($packages);
        $parentReplacer->replaceParentClassesInDirectory($config->getClassmapDirectory());
        $parentReplacer->replacePsrConstants();

        if ($config->getGenerateAutoloader()) {
            $generator = new AutoloaderGenerator($config);
            $generator->generate($mover->getFilesAutoloaderTargets());
        }

        if ($config->getDeleteVendorDirectories()) {
            $processedPackages = $this->getProcessedPackageNames($packages, $config);
            $dependencyGraph = new InstalledPackageDependencyGraph($this->workingDir);

            $mover->deletePackageVendorDirectories(
                $dependencyGraph->getSharedProcessedPackages($processedPackages)
            );
        }
    }

    /**
     * @param Package[] $packages
     * @return string[]
     */
    private function getProcessedPackageNames(array $packages, Mozart $config): array
    {
        $packages = array_filter($packages, function (Package $package) use ($config): bool {
            return ! $config->isExcludedPackage($package);
        });

        return array_values(array_unique(array_map(function (Package $package): string {
            return $package->getName();
        }, $packages)));
    }
}
