# Testing

## Test structure

```
tests/
├── Unit/           # Fast, isolated tests (no external dependencies)
├── Integration/    # Full Mozart flow tests (runs composer + Mozart)
└── Support/        # Shared test utilities
```

**Unit tests** test individual components in isolation. **Integration tests** run the full Mozart flow against real composer.json fixtures.

## Running tests locally

The test suites are exposed as Composer scripts:

```bash
composer test:unit          # unit tests
composer test:integration   # integration tests
composer test:phpunit       # both suites
```

**Docker is the recommended way to run these commands.** It guarantees the correct PHP version and extensions without any local setup. Prefix any command above with `docker compose run --rm builder`:

```bash
docker compose run --rm builder composer test:unit
docker compose run --rm builder composer test:phpunit
```

The `builder` service mounts your working directory, so code changes are reflected immediately.

## Docker services

| Service | Volume Mount | Xdebug | Use Case |
|---------|--------------|--------|----------|
| `builder` | Yes (`.:/mozart/`) | Yes | Local development - changes reflected immediately |
| `actions-tester` | No | No | CI simulation - must rebuild after changes |

**Warning:** The `actions-tester` service copies files at build time. If you edit files and run tests with `actions-tester` without rebuilding, you'll be testing stale code.

To test with `actions-tester` after making changes:

```bash
docker compose build actions-tester
docker compose run --rm actions-tester composer test:phpunit
```

In CI, the workflow pre-builds the `mozart:latest` image, which `actions-tester` then uses directly (no double-build).

CI targets the `builder` stage. Local development uses `develop`, which adds Xdebug. The [production build](docker.md#dockerfile-stages) skips both stages to avoid installing 64-bit-only development tools.

## CI checks

The full CI suite (`composer test`) runs these checks in order. All must pass before merge.

| Script | Tool | What it checks |
|---|---|---|
| `test:lint` | phpcs + `composer validate` | Code style (PSR-12), PHP 8.2-8.5 compatibility |
| `test:phpunit` | PHPUnit 11 | Unit tests (all PHP versions) + integration tests (PHP 8.2 + 8.5) |
| `test:phpstan` | PHPStan level 8 | Static type analysis on `src/` |
| `test:phpmd` | PHPMD | Code smells: codesize, cleancode, naming, unused code, design |
| `test:docs` | php-doc-check | Docblock completeness (see below) |

### Line length near the boundary

Several lines in `src/` sit just under the 120-character PSR-12 soft limit. Mechanical changes like renaming a class reference (e.g., `Exception` → `ConfigurationException`) can push a line past the limit and fail `test:lint`, even though the logic is unchanged. Always run `test:lint` after rename-style refactors.

### Docblock requirement

`php-doc-check src` requires **every public method in `src/` to have a docblock**. Missing one fails CI. This is the least obvious check — when adding a new public method, always add a docblock.

### PHPMD

Run `composer test:phpmd` to use PHPMD 3's `analyze` command. The old positional syntax emits a deprecation notice. PHPMD 3 also checks native `bool` return types for `BooleanGetMethodName`. Existing public configuration getters keep their names for compatibility and suppress only that rule on the affected methods.

When a PHPMD violation is intentional, suppress it with an annotation:

```php
/**
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class Replacer { ... }
```

Also use `@SuppressWarnings(PHPMD.UnusedFormalParameter)` for interface-mandated parameters.

## GitHub Actions

The CI workflow (`.github/workflows/main.yml`) runs:

- **Unit tests**: All PHP versions (8.2, 8.3, 8.4, 8.5)
- **Integration tests**: PHP 8.2 + 8.5 only (lowest and highest supported)

The PHP version matrix works via the `PHP_VERSION` build arg passed to Docker.

## Adding tests

### Unit tests

Add to `tests/Unit/`, mirroring the `src/` directory structure.

- Namespace: `CoenJacobs\Mozart\Tests\Unit\...`
- Example: a test for `src/Replace/GlobalScope/NameVisitor.php` goes in `tests/Unit/Replace/GlobalScope/NameVisitorTest.php`

### Integration tests

Create a directory in `tests/Integration/` with both a test class and a `composer.json` fixture:

```
tests/Integration/MyFeature/
  MyFeatureTest.php     # extends IntegrationTestCase from tests/Support/
  composer.json         # fixture with Mozart config and dependencies
```

- Namespace: `CoenJacobs\Mozart\Tests\Integration\...`
- Use `override_autoload` with a maintained dependency to reproduce a specific autoload configuration. For example, `MoverFileOnce` matches the same file by name and through its directory without disabling Composer's security checks.
- Check duplicate file discovery directly in `Classmap::getFiles()` (see `Unit/Config/ClassmapTest`). `Mover` skips source paths it has already copied, and Flysystem 3 can overwrite an existing destination. A successful run alone cannot prove that the classmap returned each file once.

### Shared test utilities

**`IntegrationTestCase`** (`tests/Support/IntegrationTestCase.php`) — Base class for integration tests. Provides:

- `copyFixtures()` — Copies the test's `composer.json` (and any other `.json` files) to an isolated temp directory
- `runComposerInstall()` — Runs `composer update` in the temp directory
- `runMozart()` — Executes `Commands\Compose` against the temp directory with mocked Symfony I/O
- Automatic setup/teardown: creates a unique temp directory per test, cleans it up after

**`AstProcessingTestTrait`** (`tests/Support/AstProcessingTestTrait.php`) — Helpers for AST visitor unit tests:

- `processCodeWithVisitor($code, $visitor)` — Parses PHP code, applies a visitor via AST traversal, returns the printed result
- `wrapCode($code)` — Wraps code in `<?php` tags for the parser
- `extractCode($code)` — Removes PHP tags from pretty-printed output

### Test naming conventions

Test methods use the pattern `it_<action>_<expected_result>`:

```php
public function it_replaces_namespace_declarations(): void
public function it_does_not_double_prefix(): void
public function it_handles_nullable_type_hints(): void
```

Tests use the `#[Test]` PHPUnit attribute.

### Regression tests

Several GitHub issues have dedicated regression tests to prevent recurrence:

| Issue | Test location | What it prevents |
|---|---|---|
| #75 | `NamespaceReplacerTest` | `use ... as` alias handling |
| #81 | `GlobalScopeReplacerTest` | Class declaration replacement |
| #89 | `Unit/Config/ClassmapTest` + `Integration/MoverFileOnce` | Duplicate file discovery when a classmap lists both a directory and a file inside it |
| #93 | `GlobalScopeReplacerTest` | Namespace-aware class replacement |
| #159 | `Integration/Psr4ArrayAutoload` | PSR-4 arrays with non-existent directories |
| #177 | `Unit/Replace/Issues/Issue177Test` + `Integration/PhpDiPackage` | Nullable type hint double-prefixing |
| #209 | `FilesHandlerTest` | Restrictive file permissions (0700/0600) from Flysystem's default private visibility |
| #241 | `Unit/Config/ClassmapTest` + `Integration/ClassmapDirectory` | Classmap directories copying files into a nested `vendor/` where prefixing skips them |
| #355 | `Unit/Composer/InstalledPackageDependencyGraphTest` + `Integration/SharedDependencyPreservation` | Shared processed dependencies being deleted from `vendor/` even though non-processed installed packages still require them |
| #324 | `Unit/Autoload/AutoloaderGeneratorTest` | `autoload.files` identifier collisions across plugins and platform-specific hash churn |
| #327 | `Unit/Autoload/AutoloaderGeneratorTest` | Incorrect generated `$baseDir` depth when `dep_directory` uses Windows separators |
| #341 | `Unit/Autoload/AutoloaderGeneratorTest` | Absolute classmap paths when scanned file paths do not exactly match the configured working directory |
| #325 | `Unit/Replace/ParentReplacerTest` | Parent files-autoloader entries with namespaced constants/functions not propagated |
| #429 | `Integration/OverlappingAutoloadFiles` | Double prefixes, unprefixed helpers shared between bundles, and mismatched guards in relative bootstrap includes when PSR or classmap paths overlap `autoload.files` |
| #326 | `Integration/FilesAutoloaderBasenameCollision` | Files autoloader flattening same-basename global files into one target |
| #413 | `Unit/Autoload/FilesAutoloaderTargetFileTest` | Skipping declared files when Windows separators or a non-canonical package path change the absolute path, or matching an undeclared file with the same basename |
| #415 | `Integration/PhpDiPackage` + `Integration/FilesAutoloadOrder` + `Integration/OverlappingAutoloadFiles` | Missing PHP-DI helpers, skipped or misordered startup files copied by other autoloaders, and repeated execution with manual `require_once` |
| #425 | `Unit/Autoload/FilesAutoloaderTargetFileTest` + `Integration/VendorCleanup` | Equivalent `autoload.files` paths failing discovery, PSR overlap checks or vendor cleanup |
| #426 | `Unit/MoverTest` | Losing the first copied destination for overlapping declarations or recording failed copies or invalid paths |
| #347 | `Unit/Replace/GlobalScope/NameVisitorTest` + `NameReplacerTest` | Combined class/constant/function map routing and suffix-based existence checks |
| #394 | `Unit/Replace/Issues/Issue394Test` | Heredoc and nowdoc value changes with unusual line endings and closing labels that fail to parse before PHP 7.3 |
| #397 | `Unit/PackageFinderTest` + `Unit/MoverTest` + `Unit/Replace/ParentReplacerTest` + `Integration/CircularDependency` | Infinite recursion when installed packages depend on each other (dependency loading and every recursive tree walker) |
| #413 | `Integration/VendorCleanup` | Deleting original packages when any declared `autoload.files` entry was skipped |
| #427 | `Integration/FilesAutoloadOrder` | Running startup files before their dependencies, unstable ordering across discovery orders, or disagreement between the static and standalone files maps |
| #428 | `Integration/DeclaredFileCollision` | Losing declared startup files to another copy at the same normalized destination or to generated autoloader cleanup and writes |
| [PR #441](https://github.com/coenjacobs/mozart/pull/441) | `Integration/PsrGlobalConstants` | Two prefixed PSR classes sharing a global constant or rewriting a local constant with the same name |
