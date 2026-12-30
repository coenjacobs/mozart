# Architecture

Mozart is a Composer dependency bundler for WordPress plugins. It copies PHP dependencies into the plugin, then rewrites their namespaces and class names to avoid conflicts with other plugins shipping the same libraries.

## Entry points

Mozart can run as a PHAR, a global Composer package, or a project dependency. All paths converge on the same execution chain:

```
bin/mozart  →  Console\Application  →  Console\Commands\Compose  →  Commands\Compose
                                    →  Console\Commands\Config   →  Commands\Config
```

`bin/mozart` detects whether it's running inside a PHAR or from source, and resolves the Composer autoloader accordingly (trying CWD vendor, global install paths, then local paths). `Console\Commands\Compose` registers a shutdown handler that catches memory exhaustion errors and prints a helpful message pointing to `docs/memory.md`, then delegates to `Commands\Compose::execute()`. `Console\Commands\Config` delegates to `Commands\Config::execute()`, which loads the configuration, applies defaults, and prints each resolved value with a source annotation.

## Execution flow

`Commands\Compose::execute()` drives the entire flow:

```
1. Load config     - Read composer.json, extract extra.mozart or create empty config, apply defaults
2. Find packages   - Resolve which packages to process (filtered or all)
3. Resolve tree    - Flatten dependency tree via PackageFinder (BFS)
4. Move files      - Copy package files to dep_directory / classmap_directory
5. Replace         - Rewrite namespaces and class names in copied files
6. Cross-replace   - Update parent packages with child package renames
7. Generate        - Write the autoloader for prefixed dependencies (if configured)
8. Cleanup         - Delete original vendor directories (if configured)
```

**Package filtering** happens in step 2. If the `packages` config lists specific slugs, only those (plus their dependencies) are resolved. If `packages` is empty, all `require` dependencies from the root `composer.json` are loaded.

In code:

```php
$mover->deleteTargetDirs($packages);
$mover->movePackages($packages);
$replacer = new Replacer($config, $builtInSymbols, $mover->getDeclaredFileTargets());
$replacer->replacePackages($packages);

$parentReplacer = new ParentReplacer($config, $replacer);
$parentReplacer->setReplacedClasses($replacer->getReplacedClasses());
$parentReplacer->replaceParentInTree($packages);
$parentReplacer->replaceParentClassesInDirectory($config->getClassmapDirectory());

if ($config->getGenerateAutoloader()) {
    $generator = new AutoloaderGenerator($config);
    $generator->generate($mover->getFilesAutoloaderTargets());
}

if ($config->getDeleteVendorDirectories()) {
    $processedPackages = array_values(array_unique(array_map(function (Package $package): string {
        return $package->getName();
    }, array_filter($packages, function (Package $package) use ($config): bool {
        return ! $config->isExcludedPackage($package);
    }))));

    $dependencyGraph = new InstalledPackageDependencyGraph($config->getWorkingDir());
    $sharedProcessedPackages = $dependencyGraph->getSharedProcessedPackages($processedPackages);
    $mover->deletePackageVendorDirectories($sharedProcessedPackages);
}
```

The `ParentReplacer` handles cross-replacement: after `Replacer` rewrites namespaces/classes within each package, `ParentReplacer` propagates those renames into parent packages. This ensures package A (which requires package B) gets updated with the new names from package B.

## Configuration

Mozart reads configuration from the consuming project's `composer.json`. If `extra.mozart` is present, those values are loaded first; otherwise Mozart starts from an empty config and applies defaults:

| Key | Required | Description |
|---|---|---|
| `dep_namespace` | No (has default) | Prefix added to namespaces. Inferred from PSR-4 autoload or package name + `\Dependencies`. |
| `dep_directory` | No (has default) | Where namespaced files are copied to. Default: `vendor-prefixed/`. |
| `classmap_prefix` | No (has default) | Prefix added to global class names. Derived from `dep_namespace` with `\` → `_`. |
| `classmap_directory` | No (has default) | Where classmap files are copied to. Default: same as `dep_directory`. |
| `constant_prefix` | No | Prefix for global-scope constants. Default: derived from `classmap_prefix` (uppercased). |
| `functions_prefix` | No | Prefix for global-scope functions. Default: derived from `classmap_prefix` (lowercased). |
| `generate_autoloader` | No | Generate Composer-compatible autoloader. Default: `true`. |
| `packages` | No | Limit which packages are processed. If empty, all `require` dependencies are processed. |
| `excluded_packages` | No | Packages to skip entirely during replacement |
| `override_autoload` | No | Override the autoloader configuration for specific packages |
| `delete_vendor_directories` | No | Whether to delete originals after moving (default: `true`) |

### Configuration loading chain

Config loading follows this path:

```
composer.json  →  PackageFactory::createPackage()
                    →  ConfigLoader::fromFile()       (JSON → PHP objects)
                    →  JsonMapper::map()
                    →  Package.extra.mozart → Mozart config object
```

`ConfigLoader` provides `fromFile()` → `fromString()` → `mapToClass()`, all ultimately delegating to `netresearch/jsonmapper` for mapping JSON to typed PHP objects. The loader accepts a target class name, so the same class serves both `Package` and `Mozart` deserialization. After mapping, `ConfigDefaultsResolver::apply()` fills in any missing values using the inference chain documented in [docs/configuration.md](configuration.md).

`PackageFactory` creates `Package` objects and **caches them by file path**. This means the same package won't be parsed twice when it appears in multiple dependency chains (diamond dependencies). It also applies `override_autoload` settings at creation time, replacing a package's autoload config before any processing.

## Dependency resolution

`PackageFinder::findPackages()` uses BFS (breadth-first search) with a visited set to flatten the dependency tree into a deduplicated list:

```php
$visited = [];
$queue = $packages;

while (!empty($queue)) {
    $package = array_shift($queue);
    if (isset($visited[$package->getName()])) continue;
    $visited[$name] = $package;
    // enqueue unvisited dependencies
}
```

Key behaviors:

- **Diamond dependencies** are handled by the `$visited` map: if A depends on B and C, and both depend on D, D is only processed once.
- **Circular dependencies** remain in the graph. The visited check ensures that each package appears once in the flattened list.
- **Non-package requirements** (like `php` or `ext-json`) are filtered out by checking for `/` in the slug.

`Package::loadDependencies()` resolves requirements recursively through `PackageFinder::getPackageBySlug()` before `findPackages()` runs. It marks each package as loading first. When a cycle leads back to that package, `PackageFactory` returns the cached instance and the loading guard stops recursion while preserving the dependency (issue #397).

Each recursive traversal of `getDependencies()` needs its own visited set. `Mover` and `Replacer` visit each package once. `ParentReplacer` also tracks dependencies separately for each parent, starting with the parent itself already marked as seen. This lets two packages update references to each other without treating either as its own dependency.

## Mover

The `Mover` class handles all file operations: preparing target directories, copying files, and cleaning up vendor directories.

### Target directory preparation

`deleteTargetDirs()` creates the `dep_directory` and `classmap_directory`, then recursively deletes existing output directories for each package. The target directory is determined per autoloader type:

- **PSR-4 / PSR-0** → `dep_directory` + namespace path
- **Classmap** → `classmap_directory` + package directory name
- **Files** → skipped (files are handled individually and may overlap with PSR-4 directories)

### File movement

`movePackages()` iterates each package's autoloaders, discovers files via `Autoloader::getFiles()`, and copies them to their target paths. Two deduplication mechanisms prevent issues:

- **Package-level**: Each package directory name is tracked. A package is only moved once even if it appears in multiple dependency chains.
- **File-level**: After a successful copy, Mozart records the project-relative destination under the source's real path. Later autoloaders skip that source, preserving the first destination (issues #89 and #426).

A successful copy can still be overwritten before the Files autoloader runs (issue #428). `DeclaredFileGuard` indexes declared sources before movement and compares destinations using Flysystem's path normalization. If two different sources target the same path and either is declared, Mozart stops before the second copy. When generation is enabled, declared files also cannot occupy `dep_directory/autoload.php` or the `composer/` tree that the generator removes and rebuilds.

`Mover::getDeclaredFileTargets()` maps each package's normalized `autoload.files` entries to those destinations in both cleanup modes. For example, PHP-DI's PSR-4 mapping places `src/functions.php` at `DI/functions.php` under `dep_directory`. Recomputing the path with the Files autoloader would add an extra `src/`. Replacement uses this map directly. For generation, `getFilesAutoloaderTargets()` sorts the same map by dependency order and keeps the first occurrence of each destination (issue #415).

### Vendor cleanup

When vendor cleanup is enabled, `Mover` checks each `autoload.files` entry against the real paths copied by all autoloaders. A missing copy stops the command before any vendor directory is deleted. This allows PSR and classmap overlaps while catching partial skips (issue #413).

`deletePackageVendorDirectories()` removes processed package directories from `vendor/`, except for processed packages that are still required by installed non-processed packages. Mozart determines that preserve-set from `vendor/composer/installed.json`, so dev-only packages can keep shared dependencies available during development while `--no-dev` installs still delete them when nothing else depends on them. If a package directory is deleted and this leaves the vendor subdirectory empty (e.g., `vendor/psr/` after removing `vendor/psr/container/`), the parent directory is also removed. Symlinked directories are skipped.

## Exceptions

Mozart uses a small exception hierarchy:

```
MozartException (base)
├── ConfigurationException  — invalid config or missing inferred requirements
└── FileOperationException  — file read/write failures (caught and skipped in replacer)
```

`ConfigurationException` is thrown early in `Commands\Compose::execute()` if Mozart still cannot resolve a required value after applying defaults and inference. `FileOperationException` is thrown by `FilesHandler` on I/O failures and is caught in the replacer loops to skip unreadable files gracefully.

## Project structure

```
src/
  Commands/Compose.php              # Main execution flow (orchestrates everything)
  Console/Commands/Compose.php      # Symfony Console wrapper (memory error handler)
  Config/                           # Configuration models (Mozart, Package, Psr4, Classmap, Files, etc.)
  Composer/Autoload/                # Autoloader abstractions (NamespaceAutoloader, AbstractAutoloader)
  Replace/
    Replacer.php                    # Orchestrator (routes packages to correct replacer)
    ParentReplacer.php              # Cross-replacement: propagates renames into parent packages
    AbstractAutoloadReplacer.php    # Abstract base (holds autoloader reference)
    AutoloadReplacer.php            # Interface: extends StringReplacer with setAutoloader()
    StringReplacer.php              # Interface: same as Replacer but for class-map style
    GlobalScope/                    # GlobalScopeReplacer, DeclarationVisitor, NameReplacer, NameVisitor
    Namespace/                      # NamespaceReplacer, PrefixVisitor
    Support/                        # AstUtils, ExistenceCheckTrait, NameNodeContextTrait
  Mover.php                         # Copies files from vendor/ to target directories
  PackageFinder.php                 # Dependency tree resolution (BFS with deduplication)
  PackageFactory.php                # Creates Package objects from composer.json
  FilesHandler.php                  # File I/O via Flysystem (read, write, copy, delete)
  Exceptions/                       # ConfigurationException, FileOperationException, MozartException

tests/
  Unit/                             # Mirrors src/ structure
  Integration/                      # Each test has its own directory with composer.json fixture
  Support/                          # IntegrationTestCase base class, AstProcessingTestTrait
```

## Flysystem visibility default

`FilesHandler` creates its `LocalFilesystemAdapter` with `Visibility::PUBLIC`. Without this, Flysystem defaults to private visibility — directories get `0700` and files get `0600`, which breaks setups where the web server user differs from the Composer user. If the adapter construction is ever changed, the permission tests in `FilesHandlerTest` will catch the regression.

## Key dependencies

| Package | Purpose |
|---|---|
| `nikic/php-parser` | AST-based PHP code transformation (v5) |
| `league/flysystem` | File system abstraction for all file I/O |
| `symfony/console` | CLI application framework |
| `symfony/finder` | File discovery (finding PHP files in directories) |
| `netresearch/jsonmapper` | Mapping JSON configuration to PHP objects |

**Note:** Mozart requires PHP 8.2+. Symfony 7.x is used as of version 1.2.0.
