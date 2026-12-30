<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\OverlappingAutoloadFiles;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class OverlappingAutoloadFilesTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        chdir($this->testsWorkingDir);
        mkdir('vendor/composer', 0777, true);
        copy(dirname(__DIR__, 3) . '/vendor/composer/ClassLoader.php', 'vendor/composer/ClassLoader.php');
    }

    private function install(string $name, array $autoload, array $files, array $require = []): void
    {
        $dir = 'vendor/' . $name . '/';
        mkdir($dir, 0777, true);
        file_put_contents($dir . 'composer.json', json_encode(compact('name', 'autoload', 'require')));
        foreach ($files as $path => $code) {
            if (!is_dir(dirname($dir . $path))) {
                mkdir(dirname($dir . $path), 0777, true);
            }
            file_put_contents($dir . $path, '<?php ' . $code);
        }
    }

    private function bundle(string $prefix, string $package): void
    {
        file_put_contents('composer.json', json_encode([
            'name' => 'example/project',
            'require' => [$package => '*'],
            'extra' => ['mozart' => [
                'dep_namespace' => $prefix,
                'dep_directory' => $prefix . '/deps/',
                'classmap_directory' => $prefix . '/classes/',
                'delete_vendor_directories' => false,
            ]],
        ]));
        $this->assertSame(0, $this->runMozart());
    }

    private function runPhp(string $script): string
    {
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output);
    }

    public static function mappings(): array
    {
        return [
            'PSR-4' => [['psr-4' => ['Lib\\' => 'src/']], 'deps/Lib/'],
            'PSR-0 outside the namespace directory' => [['psr-0' => ['Lib\\' => 'src/']], 'deps/'],
            'classmap directory' => [['classmap' => ['src/']], 'classes/example/lib/'],
            'classmap file' => [['classmap' => ['helpers.php', 'functions.php']], 'classes/example/lib/src/'],
        ];
    }

    #[Test]
    #[DataProvider('mappings')]
    public function it_prefixes_declarations_guards_and_callers_at_the_copied_paths(array $mapping, string $dir): void
    {
        $this->install('example/lib', $mapping + ['files' => ['src/helpers.php', 'src/functions.php']], [
            'src/helpers.php' => <<<'CODE'
                if (!defined('FLAG')) { define('FLAG', 42); }
                if (!function_exists('one')) { function one() { return constant('FLAG'); } }
                CODE,
            'src/functions.php' => <<<'CODE'
                namespace Helpers;
                const VALUE = 1;
                if (!function_exists('Helpers\two')) {
                    function two() { return \one() + \FLAG; }
                }
                CODE,
        ]);
        $this->install('example/app', ['files' => ['app.php']], [
            'app.php' => <<<'CODE'
                namespace App;
                function result() { return \Helpers\two() + \Helpers\VALUE + \one() + \FLAG; }
                CODE,
        ], ['example/lib' => '*']);

        $this->bundle('Acme', 'example/app');
        $dir = 'Acme/' . $dir;
        $global = file_get_contents($dir . 'helpers.php');
        $this->assertStringContainsString('function acme_one(', $global);
        $this->assertStringContainsString("function_exists('acme_one')", $global);
        $this->assertStringContainsString("defined('ACME_FLAG')", $global);
        $this->assertStringContainsString("define('ACME_FLAG', 42)", $global);
        $this->assertStringContainsString("constant('ACME_FLAG')", $global);

        $namespaced = file_get_contents($dir . 'functions.php');
        $this->assertStringContainsString('namespace Acme\Helpers;', $namespaced);
        $this->assertStringContainsString("function_exists('Acme\\Helpers\\two')", $namespaced);
        $this->assertStringContainsString('return \acme_one() + \ACME_FLAG;', $namespaced);

        $this->assertSame('169', $this->runPhp('require "Acme/deps/autoload.php"; echo Acme\App\result();'));
    }

    #[Test]
    public function it_runs_a_declared_file_once_with_manual_includes_before_or_after_the_loader(): void
    {
        $this->install('example/lib', ['psr-4' => ['Lib\\' => 'src/'], 'files' => ['src/start.php']], [
            'src/start.php' => 'echo "started";',
        ]);
        $this->bundle('Acme', 'example/lib');

        $manual = 'require_once "Acme/deps/Lib/start.php";';
        $loader = 'require "Acme/deps/autoload.php";';
        $this->assertSame('started', $this->runPhp($loader . $loader));
        $this->assertSame('started', $this->runPhp($manual . $loader));
        $this->assertSame('started', $this->runPhp($loader . $manual));
    }

    #[Test]
    public function it_does_not_chain_replacements_when_a_prefixed_name_also_exists(): void
    {
        $this->install('example/lib', ['classmap' => ['boot.php'], 'files' => ['boot.php']], [
            'boot.php' => <<<'CODE'
                function first() { return 'one'; }
                function acme_first() { return 'two'; }
                echo first(), ' ', acme_first();
                CODE,
        ]);
        $this->bundle('Acme', 'example/lib');
        $this->assertSame('one two', $this->runPhp("require 'Acme/deps/autoload.php';"));
    }

    #[Test]
    public function it_updates_both_scopes_in_an_overlapping_parent_bootstrap(): void
    {
        $this->install('example/lib', ['psr-4' => ['Lib\\' => 'src/']], [
            'src/Value.php' => 'namespace Lib; class Value {}',
        ]);
        $this->install('example/app', ['psr-0' => ['App\\' => 'src/'], 'files' => ['src/start.php']], [
            'src/start.php' => <<<'CODE'
                namespace Startup { function value() { return new \Lib\Value(); } }
                namespace {
                    if (!function_exists('start')) { function start() { return \Startup\value(); } }
                    echo get_class(start());
                }
                CODE,
        ], ['example/lib' => '*']);

        $this->bundle('Acme', 'example/app');
        $this->assertSame('Acme\Lib\Value', $this->runPhp(<<<'CODE'
            require 'Acme/deps/autoload.php';
            if (function_exists('start')) { echo ' leaked'; }
            CODE));
    }

    #[Test]
    public function it_isolates_package_root_helpers_in_either_bundle_load_order(): void
    {
        $this->install('example/collections', ['psr-4' => ['Collections\\' => ''], 'files' => ['helpers.php']], [
            'helpers.php' => <<<'CODE'
                use Collections\Collection;
                if (!function_exists('collect')) { function collect() { return new Collection(); } }
                CODE,
            'Collection.php' => <<<'CODE'
                namespace Collections;
                class Collection { public static function make() { return collect(); } }
                CODE,
        ]);

        $this->bundle('Acme', 'example/collections');
        $this->bundle('Other', 'example/collections');
        foreach ([['Acme', 'Other'], ['Other', 'Acme']] as $order) {
            $script = '';
            foreach ($order as $prefix) {
                $script .= "require '$prefix/deps/autoload.php';";
            }
            $script .= <<<'CODE'
                echo get_class(Acme\Collections\Collection::make()), ' ', get_class(Other\Collections\Collection::make());
                if (function_exists('collect')) { echo ' leaked'; }
                CODE;
            $this->assertSame('Acme\Collections\Collection Other\Collections\Collection', $this->runPhp($script));
        }
    }

    #[Test]
    public function it_preserves_standalone_files_relative_includes_and_guarded_polyfills(): void
    {
        $this->install('example/polyfill', [
            'psr-4' => ['Polyfill\\' => 'src/'],
            'files' => ['src/bootstrap.php', 'standalone.php'],
        ], [
            'src/bootstrap.php' => <<<'CODE'
                if (PHP_VERSION_ID >= 80000) { return require __DIR__ . '/./version.php'; }
                if (!function_exists('split_text')) { function split_text() { return 'legacy'; } }
                CODE,
            'src/version.php' => <<<'CODE'
                require_once __DIR__ . '/./bootstrap.php';
                if (!function_exists('str_contains')) { function str_contains($s, $part) { return false; } }
                if (!function_exists('split_text')) { function split_text(): string { return __FUNCTION__; } }
                echo split_text(), ' ';
                CODE,
            'standalone.php' => 'function standalone() { return "ready"; }',
        ]);
        $this->bundle('Acme', 'example/polyfill');
        $this->bundle('Other', 'example/polyfill');
        $code = file_get_contents('Acme/deps/Polyfill/version.php');
        $this->assertStringContainsString("function_exists('str_contains')", $code);
        $this->assertStringContainsString('function str_contains(', $code);
        $this->assertSame('acme_split_text other_split_text ready', $this->runPhp(<<<'CODE'
            require 'Acme/deps/autoload.php';
            require 'Other/deps/autoload.php';
            echo acme_standalone();
            CODE));
    }
}
