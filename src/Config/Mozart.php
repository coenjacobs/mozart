<?php

namespace CoenJacobs\Mozart\Config;

use stdClass;
use CoenJacobs\Mozart\Config\OverrideAutoload;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Exceptions\ConfigurationException;

class Mozart
{
    public string $depNamespace = '';
    public string $depDirectory = '';
    public string $classmapDir = '';
    public string $classmapPrefix = '';
    public string $constantPrefix = '';
    public string $functionsPrefix = '';

    /** @var string[] */
    public array $packages = [];

    /** @var string[] */
    public array $excludedPackages = [];

    public OverrideAutoload $overrideAutoload;
    public bool $generateAutoloader = true;
    public bool $deleteVendorDirs = true;

    public string $workingDir = '';

    public function __construct()
    {
        $this->overrideAutoload = new OverrideAutoload(new stdClass());
    }

    public function setDepNamespace(string $depNamespace): void
    {
        $this->depNamespace = $depNamespace;
    }

    public function setDepDirectory(string $depDirectory): void
    {
        $this->depDirectory = $depDirectory;
    }

    public function setClassmapDirectory(string $classmapDirectory): void
    {
        $this->classmapDir = $classmapDirectory;
    }

    public function setClassmapPrefix(string $classmapPrefix): void
    {
        $this->classmapPrefix = $classmapPrefix;
    }

    /**
     * Set the prefix for global-scope constant renaming.
     */
    public function setConstantPrefix(string $constantPrefix): void
    {
        $this->constantPrefix = $constantPrefix;
    }

    /**
     * Set the prefix for global-scope function renaming.
     */
    public function setFunctionsPrefix(string $functionsPrefix): void
    {
        $this->functionsPrefix = $functionsPrefix;
    }

    /**
     * @return string[]
     */
    public function getPackages(): array
    {
        return $this->packages;
    }

    /**
     * @param string[] $packages
     */
    public function setPackages(array $packages): void
    {
        $this->packages = $packages;
    }

    /**
     * @param string[] $excludedPackages
     */
    public function setExcludedPackages(array $excludedPackages): void
    {
        $this->excludedPackages = $excludedPackages;
    }

    public function setOverrideAutoload(stdClass $object): void
    {
        $this->overrideAutoload = new OverrideAutoload($object);
    }

    /**
     * Enable or disable autoloader generation for prefixed dependencies.
     */
    public function setGenerateAutoloader(bool $generateAutoloader): void
    {
        $this->generateAutoloader = $generateAutoloader;
    }

    /**
     * Enable or disable deletion of vendor directories after processing.
     */
    public function setDeleteVendorDirectories(bool $deleteVendorDirs): void
    {
        $this->deleteVendorDirs = $deleteVendorDirs;
    }

    public function isValidMozartConfig(): bool
    {
        $required = [ 'depNamespace', 'depDirectory', 'classmapDir', 'classmapPrefix' ];

        foreach ($required as $requiredProp) {
            if (empty($this->$requiredProp)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return the names of required configuration fields that are still empty.
     *
     * @return string[]
     */
    public function getMissingConfigFields(): array
    {
        $fields = [
            'depNamespace'  => 'dep_namespace',
            'depDirectory'  => 'dep_directory',
            'classmapDir'   => 'classmap_directory',
            'classmapPrefix' => 'classmap_prefix',
        ];

        $missing = [];
        foreach ($fields as $prop => $label) {
            if (empty($this->$prop)) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    public function isExcludedPackage(Package $package): bool
    {
        return in_array($package->getName(), $this->getExcludedPackages());
    }

    /**
     * Returns the configured dependency directory, with an appended directory
     * separator, if one isn't at the end of the configured string yet.
     */
    public function getDepDirectory(): string
    {
        $dir = str_replace('/', DIRECTORY_SEPARATOR, $this->depDirectory);
        return trim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    public function getClassmapDirectory(): string
    {
        $dir = str_replace('/', DIRECTORY_SEPARATOR, $this->classmapDir);
        return trim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /**
     * Check whether autoloader generation is enabled.
     *
     * @SuppressWarnings(PHPMD.BooleanGetMethodName)
     */
    public function getGenerateAutoloader(): bool
    {
        return $this->generateAutoloader;
    }

    /**
     * Check whether processed vendor directories should be deleted.
     *
     * @SuppressWarnings(PHPMD.BooleanGetMethodName)
     */
    public function getDeleteVendorDirectories(): bool
    {
        return $this->deleteVendorDirs;
    }

    public function getDependencyNamespace(): string
    {
        $namespace = preg_replace("/\\\{2,}$/", "\\", $this->depNamespace . "\\");

        if (empty($namespace)) {
            throw new ConfigurationException('Could not get target dependency namespace');
        }

        return $namespace;
    }

    public function getClassmapPrefix(): string
    {
        return $this->classmapPrefix;
    }

    /**
     * Get the prefix for global-scope constant renaming.
     */
    public function getConstantPrefix(): string
    {
        return $this->constantPrefix;
    }

    /**
     * Get the prefix for global-scope function renaming.
     */
    public function getFunctionsPrefix(): string
    {
        return $this->functionsPrefix;
    }

    public function getOverrideAutoload(): OverrideAutoload
    {
        return $this->overrideAutoload;
    }

    /**
     * @return string[]
     */
    public function getExcludedPackages(): array
    {
        return $this->excludedPackages;
    }

    public function setWorkingDir(string $workingDir): void
    {
        $this->workingDir = $workingDir;
    }

    public function getWorkingDir(): string
    {
        return rtrim($this->workingDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }
}
