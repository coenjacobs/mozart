<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\FilesAutoloadOrder;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class FilesAutoloadOrderTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->copyFixtures();
        chdir($this->testsWorkingDir);
        mkdir('vendor/composer', 0777, true);
        copy(__DIR__ . '/../../../vendor/composer/ClassLoader.php', 'vendor/composer/ClassLoader.php');
    }

    private function installPackage(string $name, array $requires, array $files): void
    {
        $dir = 'vendor/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode([
            'name' => $name,
            'require' => (object) array_fill_keys($requires, '*'),
            'autoload' => ['files' => array_keys($files)],
        ]));
        foreach ($files as $path => $code) {
            $file = $dir . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, '<?php ' . $code);
        }
    }

    private function runLoader(): string
    {
        $this->assertSame(0, $this->runMozart());
        $script = escapeshellarg('require "vendor-prefixed/autoload.php";');
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . $script . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output);
    }

    #[Test]
    public function it_initializes_dependencies_before_callers_in_declaration_order(): void
    {
        $this->installPackage('example/app', ['example/library'], [
            'start.php' => 'echo child_helper();',
            'finish.php' => 'echo "finish";',
        ]);
        $this->installPackage('example/library', [], [
            'src/functions.php' => 'function child_helper() { return "ready "; }',
            'src/ignored.php' => 'echo "ignored ";',
            'legacy/init.php' => 'echo "init ";',
            'setup.php' => 'echo "setup ";',
            'classes/start.php' => 'echo "start ";',
        ]);
        $config = json_decode(file_get_contents('composer.json'));
        $config->extra->mozart->override_autoload = ['example/library' => [
            'psr-4' => ['Lib\\' => 'src/'],
            'psr-0' => ['Legacy\\' => 'legacy/'],
            'classmap' => ['classes/'],
            'files' => ['classes/start.php', 'setup.php', 'legacy/init.php', 'src/functions.php', './setup.php'],
        ]];
        file_put_contents('composer.json', json_encode($config));

        $this->assertSame('start setup init ready finish', $this->runLoader());

        $files = require 'vendor-prefixed/composer/autoload_files.php';
        require 'vendor-prefixed/composer/autoload_static.php';
        $class = 'Composer\\Autoload\\MozartStaticInit' . md5('Example\\Dependencies\\');
        $this->assertSame(array_map('realpath', $files), array_map('realpath', $class::$files));
        $this->assertSame([
            realpath('vendor-prefixed/example/library/start.php'),
            realpath('vendor-prefixed/example/library/setup.php'),
            realpath('vendor-prefixed/init.php'),
            realpath('vendor-prefixed/Lib/functions.php'),
            realpath('vendor-prefixed/example/app/start.php'),
            realpath('vendor-prefixed/example/app/finish.php'),
        ], array_map('realpath', array_values($files)));
    }

    #[Test]
    public function it_runs_a_shared_dependency_once_before_both_branches(): void
    {
        $this->installPackage('example/app', ['example/right', 'example/left'], ['app.php' => 'echo "app";']);
        $this->installPackage('example/right', ['example/shared'], ['right.php' => 'echo "right ";']);
        $this->installPackage('example/left', ['example/shared'], ['left.php' => 'echo "left ";']);
        $this->installPackage('example/shared', [], ['shared.php' => 'echo "shared ";']);

        $this->assertSame('shared left right app', $this->runLoader());
    }

    #[Test]
    public function it_follows_dependencies_through_a_package_without_startup_files(): void
    {
        $this->installPackage('example/app', ['example/bridge'], ['app.php' => 'echo "app";']);
        $this->installPackage('example/bridge', ['example/library'], []);
        $this->installPackage('example/library', [], ['library.php' => 'echo "library ";']);

        $this->assertSame('library app', $this->runLoader());
    }

    public static function packageOrders(): array
    {
        return [
            'forward' => [['example/lib2', 'example/lib10']],
            'reverse' => [['example/lib10', 'example/lib2']],
        ];
    }

    #[Test]
    #[DataProvider('packageOrders')]
    public function it_breaks_ties_by_name_and_respects_selection_and_exclusions(array $packages): void
    {
        $config = json_decode(file_get_contents('composer.json'));
        $config->extra->mozart->packages = $packages;
        $config->extra->mozart->excluded_packages = ['example/excluded'];
        file_put_contents('composer.json', json_encode($config));

        $this->installPackage('example/app', [], ['app.php' => 'echo "unselected";']);
        $this->installPackage('example/lib10', ['example/base'], ['a.php' => 'echo "ten";']);
        $this->installPackage('example/base', [], ['base.php' => 'echo "base ";']);
        $this->installPackage('example/lib2', ['example/excluded'], ['z.php' => 'echo "two ";']);
        $this->installPackage('example/excluded', [], ['ignored.php' => 'echo "excluded";']);

        $this->assertSame('base two ten', $this->runLoader());
    }

    #[Test]
    public function it_orders_a_cycle_consistently_from_either_entry_point(): void
    {
        $this->installPackage('example/app', ['example/other'], ['app.php' => 'echo "app";']);
        $this->installPackage('example/other', ['example/app'], ['other.php' => 'echo "other";']);

        $first = $this->runLoader();
        $this->assertContains($first, ['appother', 'otherapp']);

        $config = json_decode(file_get_contents('composer.json'));
        $config->require = ['example/other' => '*'];
        file_put_contents('composer.json', json_encode($config));
        $this->assertSame($first, $this->runLoader());
    }
}
