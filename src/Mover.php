<?php

namespace CoenJacobs\Mozart;

use CoenJacobs\Mozart\Autoload\DeclaredFileGuard;
use CoenJacobs\Mozart\Autoload\FilesAutoloadSorter;
use CoenJacobs\Mozart\Composer\Autoload\Autoloader;
use CoenJacobs\Mozart\Config\Classmap;
use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Config\Psr0;
use CoenJacobs\Mozart\Config\Psr4;
use CoenJacobs\Mozart\Exceptions\FileOperationException;
use Symfony\Component\Finder\SplFileInfo;

class Mover
{
    protected Mozart $config;
    protected FilesHandler $files;

    /** @var array<string, Package> Moved packages keyed by name. */
    protected array $movedPackages = [];

    /** @var array<string, string> Project-relative destinations keyed by source real path. */
    protected array $movedFiles = [];

    private DeclaredFileGuard $declaredFiles;

    /** @var array<string, array<string, string>> Copied declarations by package and normalized source path. */
    private array $declaredFileTargets = [];

    /** @var array<string, string[]> Eager-load targets grouped by package name. */
    protected array $fileTargets = [];

    public function __construct(Mozart $config)
    {
        $this->config = $config;
        $this->files = new FilesHandler($config);
        $this->declaredFiles = new DeclaredFileGuard($config);
    }

    /**
     * Create the required `dep_directory` and `classmap_directory` and delete
     * targetDirs of packages about to be moved.
     *
     * @param Package[] $packages The packages to delete the target directories
     * for, which will be moved in the next step.
     */
    public function deleteTargetDirs($packages): void
    {
        $this->files->createDirectory($this->config->getDepDirectory());
        $this->files->createDirectory($this->config->getClassmapDirectory());

        $visited = [];

        foreach ($packages as $package) {
            $this->deleteDepTargetDirs($package, $visited);
        }
    }

    /**
     * Delete the directories about to be used for packages earmarked for Mozart
     * namespacing.
     *
     * @param array<int,bool> $visited
     */
    private function deleteDepTargetDirs(Package $package, array &$visited): void
    {
        $packageId = spl_object_id($package);

        if (isset($visited[$packageId])) {
            return;
        }

        $visited[$packageId] = true;

        foreach ($package->getAutoloaders() as $autoloader) {
            $autoloaderType = get_class($autoloader);
            $outputDir = '';

            switch ($autoloaderType) {
                case Psr0::class:
                case Psr4::class:
                    $outputDir = $autoloader->getOutputDir(
                        $this->config->getDepDirectory(),
                        $autoloader->getSearchNamespace()
                    );
                    break;
                case Classmap::class:
                    $outputDir = $autoloader->getOutputDir(
                        $this->config->getClassmapDirectory(),
                        $package->getDirectoryName()
                    );
                    break;
                case Files::class:
                    // Files autoloader handles individual files that go to either
                    // dep_directory (if namespaced) or classmap_directory (if global).
                    // We don't delete directories for files autoloader since files
                    // are handled individually and may overlap with PSR-4 directories.
                    break;
            }

            if (empty($outputDir)) {
                continue;
            }

            $this->files->deleteDirectory($outputDir);
        }

        foreach ($package->getDependencies() as $subPackage) {
            $this->deleteDepTargetDirs($subPackage, $visited);
        }
    }

    private function deleteEmptyDirs(): void
    {
        if ($this->files->isDirectoryEmpty($this->config->getDepDirectory())) {
            $this->files->deleteDirectory($this->config->getDepDirectory());
        }

        if ($this->files->isDirectoryEmpty($this->config->getClassmapDirectory())) {
            $this->files->deleteDirectory($this->config->getClassmapDirectory());
        }
    }

    /**
     * @param Package[] $packages
     */
    public function movePackages($packages): void
    {
        // PSR and classmap loaders can overwrite a declaration before the Files loader runs.
        foreach ($packages as $package) {
            if ($this->shouldPackageBeMoved($package)) {
                $this->declaredFiles->indexPackage($package);
            }
        }

        foreach ($packages as $package) {
            $this->movePackage($package);
        }

        $this->deleteEmptyDirs();
    }

    /**
     * Moves each file for each autoloader, for the provided package. Each
     * package will only be moved once, to prevent duplicates, so the package
     * name is registered at the end of the method.
     */
    private function movePackage(Package $package): void
    {
        if (!$this->shouldPackageBeMoved($package)) {
            return;
        }

        foreach ($package->getAutoloaders() as $autoloader) {
            $filesToMove = $autoloader->getFiles($this->files);

            foreach ($filesToMove as $foundFile) {
                $this->moveFile($autoloader, $foundFile);
            }

            if ($autoloader instanceof Files) {
                $this->resolveDeclaredFiles($autoloader);
            }
        }

        $this->movedPackages[$package->getName()] = $package;
    }

    private function resolveDeclaredFiles(Files $autoloader): void
    {
        $package = $autoloader->getPackage();

        // Files runs last, so PSR and classmap copies count towards the same declarations.
        foreach ($this->declaredFiles->declaredFilePaths($autoloader) as $file => $path) {
            if ($path !== false && isset($this->movedFiles[$path])) {
                $this->declaredFileTargets[$package->getName()][$file] = $this->movedFiles[$path];
                continue;
            }

            if ($this->config->getDeleteVendorDirectories()) {
                throw new FileOperationException(
                    "Skipped vendor cleanup because Mozart did not copy autoload.files entry "
                    . "'{$file}' from package '{$package->getName()}'."
                );
            }
        }
    }

    private function shouldPackageBeMoved(Package $package): bool
    {
        if (isset($this->movedPackages[$package->getName()])) {
            return false;
        }

        if ($this->config->isExcludedPackage($package)) {
            return false;
        }

        return true;
    }

    private function moveFile(Autoloader $autoloader, SplFileInfo $file): void
    {
        $path = $file->getRealPath();
        if ($path === false || isset($this->movedFiles[$path])) {
            return;
        }

        $targetFile = $autoloader->getTargetFilePath($file);
        $destination = $this->declaredFiles->checkDestination($path, $targetFile);
        $this->copyFile($file, $targetFile);
        $this->declaredFiles->recordCopy($path, $destination);
        $this->movedFiles[$path] = $targetFile;

        if ($autoloader instanceof Files) {
            $this->fileTargets[$autoloader->getPackage()->getName()][] = $targetFile;
        }
    }

    private function copyFile(SplFileInfo $file, string $targetFile): void
    {
        $this->files->copyFile(
            str_replace($this->config->getWorkingDir(), '', $file->getPathname()),
            $targetFile
        );
    }

    /**
     * Get copied autoload.files destinations, including files moved by PSR and classmap autoloaders.
     *
     * @return array<string, array<string, string>> Project-relative paths keyed by package and normalized declaration.
     */
    public function getDeclaredFileTargets(): array
    {
        return $this->declaredFileTargets;
    }

    /**
     * Get target paths of files moved from Files autoloaders.
     *
     * These files need eager loading (require_once) because they may define
     * functions or execute initialization code that can't be autoloaded.
     *
     * @return array<string>
     */
    public function getFilesAutoloaderTargets(): array
    {
        return (new FilesAutoloadSorter($this->movedPackages))->sort($this->fileTargets);
    }

    /**
     * Deletes all the packages that are moved from the /vendor/ directory to
     * prevent packages that are prefixed/namespaced from being used or
     * influencing the output of the code. They just need to be gone.
     *
     * @param string[] $preservedPackages Package names that should remain in
     * vendor because non-processed installed packages still depend on them.
     */
    public function deletePackageVendorDirectories(array $preservedPackages = []): void
    {
        $preservedLookup = array_fill_keys($preservedPackages, true);

        foreach ($this->movedPackages as $packageName => $package) {
            if (isset($preservedLookup[$packageName])) {
                continue;
            }

            $packageDir = 'vendor' . DIRECTORY_SEPARATOR . $package->getDirectoryName();
            if (!is_dir($packageDir) || is_link($packageDir)) {
                continue;
            }

            $this->files->deleteDirectory($packageDir);

            /**
             * Delete parent directory too if it became empty (because that
             * package was the only one from that vendor).
             */
            $parentDir = dirname($packageDir);
            if ($this->files->isDirectoryEmpty($parentDir)) {
                $this->files->deleteDirectory($parentDir);
            }
        }
    }
}
