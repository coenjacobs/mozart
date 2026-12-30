# Autoloader Types

Each Composer package can have multiple autoloader types defined in its `composer.json`. The autoloader type determines three things in Mozart:

1. **How files are discovered** for the package
2. **Where files are moved** to in the target project
3. **Which replacer** handles the code transformation

## Overview

| Type | Class | Moved to | Replacer | Base class |
|---|---|---|---|---|
| PSR-4 | `Config\Psr4` | `dep_directory` | `NamespaceReplacer` | `NamespaceAutoloader` |
| PSR-0 | `Config\Psr0` | `dep_directory` | `NamespaceReplacer` | `NamespaceAutoloader` |
| Classmap | `Config\Classmap` | `classmap_directory` | `GlobalScopeReplacer` | `AbstractAutoloader` |
| Files | `Config\Files` | Both (depends on file) | Either (depends on file) | `AbstractAutoloader` |

## Processing order

`Config\Autoload::setupAutoloaders()` processes autoloader types in a specific order: PSR-4 first, then PSR-0, then classmap, then **files last**. This order matters because the Files autoloader uses `isInsidePsrPath()` to skip files already covered by PSR-4 or PSR-0 paths. If files were processed first, this overlap detection wouldn't work.

## PSR-4 and PSR-0

Both extend `NamespaceAutoloader` and share the same file discovery and moving logic. The difference is in target path resolution:

- **PSR-4** overrides `getNamespacePath()` to convert the namespace to a directory path (e.g., `Foo\Bar` → `Foo/Bar/`). Files are placed under `dep_directory/Foo/Bar/`.
- **PSR-0** inherits the default `getNamespacePath()` which returns an empty string. Files go directly into `dep_directory/` without namespace-based subdirectories.

Both share `getSearchNamespace()` which returns the namespace trimmed of trailing backslashes.

**File discovery:** Iterates `paths` from the autoload config, resolves each to a directory under `vendor/{package}/`, and collects all files recursively.

**Key edge case — array paths:** PSR-4 autoload entries can be either a string or an array:

```json
{
    "autoload": {
        "psr-4": {
            "Namespace\\": "src/"
        }
    }
}
```

or:

```json
{
    "autoload": {
        "psr-4": {
            "Namespace\\": ["src/", "lib/"]
        }
    }
}
```

When paths is an array, some directories may not exist on disk. `NamespaceAutoloader::getFiles()` skips non-existent directories with an `is_dir()` check.

## Classmap

Handles packages that define classmap autoloading. The config can contain both directory paths and individual `.php` file paths:

```json
{
    "autoload": {
        "classmap": ["src/", "lib/helpers.php"]
    }
}
```

**File discovery:** Directories are scanned recursively for all files. Individual `.php` files are found by name within the package directory. Non-existent directories are skipped.

**Target paths:** Under `classmap_directory/{package}/`, Mozart uses Finder's path relative to the scanned directory. Both `src` and `src/` map `src/sub/Foo.php` to `sub/Foo.php`. An individual file matched by name keeps its package-relative path. Reconstructing the source prefix with a double separator left a nested `vendor/` in the output, which Finder skips during replacement (issue #241).

**Replacement:** Uses `GlobalScopeReplacer` which only renames class/interface/trait declarations in the global namespace. See [Replace Pipeline](replace-pipeline.md) for the two-pass process.

## Files

The most complex autoloader type. Handles Composer's `files` autoloading:

```json
{
    "autoload": {
        "files": ["src/functions.php", "src/helpers.php"]
    }
}
```

**Complexity:** Unlike the other types, the Files autoloader can't assume anything about the content of each file. Each file might be:

- A namespaced file (has a `namespace` declaration) — routed to `dep_directory`, processed with `NamespaceReplacer`
- A global-scope file (no namespace) — routed to `classmap_directory`, processed with `GlobalScopeReplacer`

**Package-relative paths:** Mozart normalizes `files`, PSR-4 and PSR-0 paths when reading the autoload config. Discovery, PSR overlap checks and vendor cleanup must agree that `src/f.php`, `src\f.php`, `./src/f.php` and `src//f.php` name the same file (issue #425). Normalization leaves `..` segments and trailing separators intact so an invalid file declaration cannot become a valid match.

**File discovery:** Finder searches the package by basename. `Files::getFiles()` compares Finder's `getRelativePathname()` with the full normalized `autoload.files` entry using forward slashes. Stripping the package directory from `getRealPath()` can silently miss files when Windows uses mixed separators or a symlink changes the absolute path (issue #413). Mozart uses real paths to deduplicate files and verify successful copies before vendor cleanup.

**Namespace detection:** `Files::getDetectedNamespace()` parses each file's AST to find a `Namespace_` node. Results are cached in `$detectedNamespaces`.

**Overlapping declarations:** `isInsidePsrPath()` skips PSR-covered entries during Files discovery. Replacement still needs the declared files that PSR or classmap autoloaders copied (issue #429). It uses `Mover::getDeclaredFileTargets()` because a standalone Files path can point somewhere else. For example, a global helper under a package-root PSR-4 mapping needs both its namespace imports and its global declarations prefixed at the PSR-4 destination.

**Target path determination:** `Files::getTargetFilePath()` routes based on detected namespace, preserving the source-relative directory to avoid basename collisions:
- Namespaced file → `dep_directory/{namespace path}/{relative dir}/{filename}`
- Global file → `classmap_directory/{package name}/{relative dir}/{filename}`

The `{relative dir}` is the directory portion of the file's path within the package (e.g. `src` for `src/helpers.php`). Files at the package root have no extra directory segment. This prevents two files with the same basename from different directories (e.g. `src/helpers.php` and `lib/helpers.php`) from silently overwriting each other.

## Autoloader class hierarchy

```
Autoloader (interface)
  └── AbstractAutoloader (abstract)
        ├── NamespaceAutoloader (abstract)
        │     ├── Psr4
        │     └── Psr0
        ├── Classmap
        └── Files
```

All autoloaders implement:
- `processConfig($autoloadConfig)` — Parse the autoload entry from composer.json
- `getFiles(FilesHandler)` — Discover files to process
- `getTargetFilePath(SplFileInfo)` — Determine where a file should be moved to
- `getSearchNamespace()` — Return the namespace to search for (throws on Classmap/Files)
- `getOutputDir($basePath, $autoloadPath)` — Combines a base directory with an autoload-specific path (e.g., `dep_directory` + namespace path), converting backslashes to `DIRECTORY_SEPARATOR`

## Generated autoloader

When `generate_autoloader` is enabled, Mozart generates a Composer-compatible autoloader inside `dep_directory/` after all packages have been moved and prefixed. This autoloader handles PSR-4, classmap, and files autoloading for the prefixed dependencies.

**Output structure:**

```
dep_directory/
├── autoload.php                  # Entry point: require_once this file
├── composer/
│   ├── ClassLoader.php           # Copied from vendor/composer/
│   ├── autoload_real.php         # Bootstrap with unique init class
│   ├── autoload_static.php       # Static arrays (OPcache-friendly)
│   ├── autoload_classmap.php     # FQCN → file path
│   ├── autoload_psr4.php         # Namespace prefix → directory
│   ├── autoload_files.php        # Files for eager loading (if any)
│   └── LICENSE                   # Composer's MIT license
└── ... (dependency files)
```

**How it works:**

- **PSR-4:** A single entry maps `dep_namespace\` → `dep_directory/`, covering all namespaced packages.
- **Classmap:** Scans both `dep_directory/` and `classmap_directory/` using `composer/class-map-generator` to find all class/interface/trait/enum declarations.
- **Files:** The generated loader runs each copied `autoload.files` entry with `require_once`, including entries copied by PSR-4, PSR-0 or classmap autoloaders (issue #415). Skipping a duplicate copy during Files discovery must still leave the declaration eligible for eager loading. Both `autoload_files.php` and the runtime map in `autoload_static.php` use the same ordered destinations after package exclusions and `override_autoload`.
- **Files order:** A package can call a dependency's helper as soon as its startup file runs (issue #427). `FilesAutoloadSorter` orders the registered targets separately from movement and replacement. It counts direct and transitive dependents, including packages without startup files, and loads higher counts first. Ties use natural alphabetical package order. Each package keeps its declared file order, and cycles stop at the first repeated package.
- **Files identifiers:** `autoload.files` entries are keyed by a hash of the normalized target path plus the generated autoloader hash. This keeps eager-loaded files stable across Windows/Unix path separators and prevents collisions when multiple Mozart-bundled plugins move the same file to the same relative path.
- **Conflict prevention:** Uses `md5(dep_namespace)` to generate unique class names (`MozartAutoloaderInit{hash}`), preventing conflicts when multiple Mozart-processed plugins coexist.
- **Path normalization:** Generated classmap and array files always use forward-slash relative paths. When scanned classmap paths do not exactly string-match the configured working directory, Mozart computes a safe relative path instead of emitting an absolute path.
- **Windows depth handling:** Generated `autoload_*.php` array files normalize `dep_directory` before calculating `$baseDir`, so nested directories like `src\dependencies\` resolve correctly on Windows.

**Execution order:** Autoloader generation happens after replacement (so classmap scanning finds prefixed names) and before vendor deletion (so `ClassLoader.php` can be copied from `vendor/composer/`).

**Overlap with project autoloader:** Users who already have PSR-4/classmap entries in their project's `composer.json` can keep them. PHP's `spl_autoload_register` supports multiple autoloaders; whichever finds the class first wins. Both point to the same files.

## Nested vendor directories

`FilesHandler::getFilesFromPath()` uses Symfony Finder with `->exclude('vendor')` to avoid descending into nested vendor directories. Without this, a package that contains its own `vendor/` directory (e.g., from a committed lock file) would have those nested dependencies incorrectly processed.
