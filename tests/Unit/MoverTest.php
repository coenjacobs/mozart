<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit;

use CoenJacobs\Mozart\Composer\Autoload\Autoloader;
use CoenJacobs\Mozart\Config\ConfigLoader;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Exceptions\FileOperationException;
use CoenJacobs\Mozart\Mover;
use CoenJacobs\Mozart\PackageFactory;
use CoenJacobs\Mozart\PackageFinder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;
use Symfony\Component\Finder\SplFileInfo;

class MoverTest extends TestCase
{
    /**
     * A temporary directory for creating and deleting files for these tests.
     */
    protected string $testsWorkingDir;

    /**
     * composer->extra->mozart settings
     */
    protected Mozart $config;

    public function setUp(): void
    {
        parent::setUp();

        $this->testsWorkingDir = __DIR__ . '/temptestdir';
        if (!file_exists($this->testsWorkingDir)) {
            mkdir($this->testsWorkingDir);
        }

        $pimpleAutoload = json_decode("{ \"psr-0\" : { \"Pimple\" : [ \"src/\" ]  } }");
        $htmlpurifierAutoload = json_decode("{ \"classmap\" : { \"Pimple\" => [ \"library/\" ]  } }");

        $configArgs = array(
            'dep_directory' => "/dep_directory/",
            'classmap_directory' => "/classmap_directory/",
            'packages' => array(
                "pimple/pimple",
                "ezyang/htmlpurifier",
            ),
            'override_autoload' => array(
                'pimple/pimple' => $pimpleAutoload,
                'ezyang/htmlpurifier' => $htmlpurifierAutoload,
            ),
        );

        $loader = new ConfigLoader();
        $this->config = $loader->fromString(json_encode($configArgs), Mozart::class);
        $this->config->setWorkingDir($this->testsWorkingDir);
    }

    /**
     * If the specified `dep_directory` or `classmap_directory` are absent,
     * create them.
     */
    #[Test]
    public function it_creates_absent_dirs(): void
    {
        $mover = new Mover($this->config);

        $packages = array();

        $mover->deleteTargetDirs($packages);

        $this->assertTrue(file_exists($this->testsWorkingDir . DIRECTORY_SEPARATOR
                                      . $this->config->getDepDirectory()));
        $this->assertTrue(file_exists($this->testsWorkingDir . DIRECTORY_SEPARATOR
                                      . $this->config->getClassmapDirectory()));
    }

    #[Test]
    public function it_handles_circular_dependencies_when_deleting_target_dirs(): void
    {
        $mover = new Mover($this->config);

        $packageA = new Package();
        $packageA->name = 'vendor/a';
        $packageA->setAutoload((object) ['classmap' => ['src/']]);
        $packageB = new Package();
        $packageB->name = 'vendor/b';
        $packageB->setAutoload((object) ['classmap' => ['src/']]);
        $packageA->registerDependency($packageB);
        $packageB->registerDependency($packageA);

        $output = $this->config->getWorkingDir() . $this->config->getClassmapDirectory();
        foreach (['vendor/a', 'vendor/b', 'vendor/unrelated'] as $directory) {
            mkdir($output . $directory, 0777, true);
            file_put_contents($output . $directory . '/stale.php', '<?php');
        }

        $mover->deleteTargetDirs([$packageA]);

        $this->assertDirectoryDoesNotExist($output . 'vendor/a');
        $this->assertDirectoryDoesNotExist($output . 'vendor/b');
        $this->assertFileExists($output . 'vendor/unrelated/stale.php');
    }

    /**
     * If the specified `dep_directory` or `classmap_directory` already exists
     * with contents, it is not an issue.
     */
    #[Test]
    public function it_is_unpertrubed_by_existing_dirs(): void
    {
        $mover = new Mover($this->config);

        $depPath = $this->config->getWorkingDir() . $this->config->getDepDirectory();
        $classmapPath = $this->config->getWorkingDir() . $this->config->getClassmapDirectory();

        if (!file_exists($depPath)) {
            mkdir($depPath);
        }
        if (!file_exists($classmapPath)) {
            mkdir($classmapPath);
        }

        $this->assertDirectoryExists($depPath);
        $this->assertDirectoryExists($classmapPath);

        $packages = array();

        ob_start();

        $mover->deleteTargetDirs($packages);

        $output = ob_get_clean();

        $this->assertEmpty($output);
    }

    /**
     * If the specified `dep_directory` or `classmap_directory` contains a
     * subdir we are going to need when moving, delete the subdir.
     */
    #[Test]
    public function it_deletes_subdirs_for_packages_about_to_be_moved(): void
    {
        mkdir($this->testsWorkingDir . DIRECTORY_SEPARATOR . $this->config->getDepDirectory());
        mkdir($this->testsWorkingDir . DIRECTORY_SEPARATOR . $this->config->getClassmapDirectory());

        mkdir($this->testsWorkingDir . DIRECTORY_SEPARATOR . $this->config->getDepDirectory() . 'Pimple');
        mkdir($this->testsWorkingDir . DIRECTORY_SEPARATOR . $this->config->getClassmapDirectory() . 'ezyang');

        $packages = array();
        foreach ($this->config->getPackages() as $packageString) {
            $testDummyComposerDir = $this->testsWorkingDir . DIRECTORY_SEPARATOR . 'vendor'
                                    . DIRECTORY_SEPARATOR . $packageString;
            @mkdir($testDummyComposerDir, 0777, true);
            $testDummyComposerPath = $testDummyComposerDir . DIRECTORY_SEPARATOR . 'composer.json';
            $testDummyComposerContents = json_encode(new stdClass());

            file_put_contents($testDummyComposerPath, $testDummyComposerContents);

            $overrideAutoload = $this->config->getOverrideAutoload();
            if (!empty($overrideAutoload)) {
                $overrideAutoload = $overrideAutoload->getByKey($packageString);
            }
            $factory = new PackageFactory();
            $finder = new PackageFinder();
            $parsedPackage = $factory->createPackage($testDummyComposerPath, $overrideAutoload);
            $parsedPackage->loadDependencies($finder);
            $packages[] = $parsedPackage;
        }

        $mover = new Mover($this->config);
        $mover->deleteTargetDirs($packages);

        $this->assertDirectoryDoesNotExist($this->testsWorkingDir . $this->config->getDepDirectory() . 'Pimple');
        $this->assertDirectoryDoesNotExist($this->testsWorkingDir . $this->config->getDepDirectory() . 'ezyang');
    }

    private function installPackage(string $name, array $autoload, array $files): void
    {
        $dir = $this->testsWorkingDir . '/vendor/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode(['name' => $name, 'autoload' => $autoload]));
        foreach ($files as $path => $contents) {
            $file = $dir . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $contents);
        }
    }

    private function loadPackages(array $names): array
    {
        $finder = new PackageFinder();
        $finder->setConfig($this->config);
        return $finder->getPackagesBySlugs($names);
    }

    private function targetPath(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_registers_each_first_copy_once_in_dependency_and_declaration_order(bool $cleanup): void
    {
        $this->config->setDeleteVendorDirectories($cleanup);
        $this->installPackage('example/app', ['files' => ['start.php']], ['start.php' => '<?php']);
        $this->installPackage('example/lib', [
            'psr-4' => ['DI\\' => 'src/', 'Second\\' => 'src/'],
            'psr-0' => ['Legacy' => 'legacy/'],
            'classmap' => ['src/', 'classes/'],
            'files' => [
                './src\\functions.php', 'setup.php', 'legacy/Legacy/init.php',
                'classes/sub/helpers.php', 'lib/functions.php', 'setup.php', 'src/../src/functions.php',
            ],
        ], [
            'src/functions.php' => '<?php namespace DI;',
            'src/Other.php' => '<?php namespace DI;',
            'legacy/Legacy/init.php' => '<?php',
            'classes/sub/helpers.php' => '<?php',
            'lib/functions.php' => '<?php namespace Extra;',
            'setup.php' => '<?php',
        ]);
        [$app, $lib] = $this->loadPackages(['example/app', 'example/lib']);
        $app->registerDependency($lib);
        $mover = new Mover($this->config);
        $mover->movePackages([$app, $lib, $lib]);

        $dep = $this->config->getDepDirectory();
        $classes = $this->config->getClassmapDirectory();
        $targets = [
            'src/functions.php' => $this->targetPath($dep . 'DI/functions.php'),
            'setup.php' => $this->targetPath($classes . 'example/lib/setup.php'),
            'legacy/Legacy/init.php' => $this->targetPath($dep . 'Legacy/init.php'),
            'classes/sub/helpers.php' => $this->targetPath($classes . 'example/lib/sub/helpers.php'),
            'lib/functions.php' => $this->targetPath($dep . 'Extra/lib/functions.php'),
        ];
        $start = $this->targetPath($classes . 'example/app/start.php');
        $this->assertSame([
            'example/app' => ['start.php' => $start],
            'example/lib' => $targets + ['src/../src/functions.php' => $targets['src/functions.php']],
        ], $mover->getDeclaredFileTargets());
        $this->assertSame([...array_values($targets), $start], $mover->getFilesAutoloaderTargets());

        $root = $this->config->getWorkingDir();
        foreach ($targets as $source => $target) {
            $this->assertFileEquals($root . 'vendor/example/lib/' . $source, $root . $target);
        }
        $this->assertFileDoesNotExist($root . $dep . 'Second/functions.php');
        $this->assertFileDoesNotExist($root . $classes . 'example/lib/functions.php');
        $this->assertFileDoesNotExist($root . $dep . 'DI/src/functions.php');
    }

    #[Test]
    public function it_resolves_only_effective_declarations_of_included_packages(): void
    {
        $this->installPackage('example/lib', ['files' => ['original.php']], [
            'original.php' => '<?php',
            'src/init.php' => '<?php namespace Lib;',
        ]);
        $this->installPackage('example/excluded', ['files' => ['skip.php']], ['skip.php' => '<?php']);
        $this->config->setExcludedPackages(['example/excluded']);
        $this->config->setOverrideAutoload((object) [
            'example/lib' => (object) ['psr-4' => ['Lib\\' => 'src/'], 'files' => ['src/init.php']],
        ]);
        $mover = new Mover($this->config);
        $mover->movePackages($this->loadPackages(['example/lib', 'example/excluded']));

        $target = $this->targetPath($this->config->getDepDirectory() . 'Lib/init.php');
        $this->assertSame(['example/lib' => ['src/init.php' => $target]], $mover->getDeclaredFileTargets());
        $this->assertSame([$target], $mover->getFilesAutoloaderTargets());
    }

    #[Test]
    public function it_omits_uncopied_declarations_when_cleanup_is_disabled(): void
    {
        $this->config->setDeleteVendorDirectories(false);
        $this->installPackage('example/lib', ['files' => ['missing.php', 'init.php']], ['init.php' => '<?php']);
        $mover = new Mover($this->config);
        $mover->movePackages($this->loadPackages(['example/lib']));

        $target = $this->targetPath($this->config->getClassmapDirectory() . 'example/lib/init.php');
        $this->assertSame(['example/lib' => ['init.php' => $target]], $mover->getDeclaredFileTargets());
        $this->assertSame([$target], $mover->getFilesAutoloaderTargets());
    }

    #[Test]
    public function it_skips_files_that_disappear_after_discovery(): void
    {
        $file = new SplFileInfo($this->testsWorkingDir . '/missing.php', '', 'missing.php');
        $loader = $this->createMock(Autoloader::class);
        $loader->method('getFiles')->willReturn([$file]);
        $loader->expects($this->never())->method('getTargetFilePath');
        $package = $this->createStub(Package::class);
        $package->method('getName')->willReturn('example/lib');
        $package->method('getAutoloaders')->willReturn([$loader]);
        $mover = new Mover($this->config);
        $mover->movePackages([$package]);

        $this->assertSame([], $mover->getDeclaredFileTargets());
        $this->assertSame([], $mover->getFilesAutoloaderTargets());
    }

    #[Test]
    public function it_records_a_failed_copy_only_after_a_successful_retry(): void
    {
        $this->installPackage('example/lib', ['files' => ['init.php']], ['init.php' => '<?php']);
        $packages = $this->loadPackages(['example/lib']);
        $mover = new Mover($this->config);
        $classes = $this->config->getClassmapDirectory();
        $blocker = $this->config->getWorkingDir() . $classes . 'example';
        mkdir(dirname($blocker));
        file_put_contents($blocker, 'blocks directory creation');
        try {
            $mover->movePackages($packages);
            $this->fail('Expected the copy to fail.');
        } catch (FileOperationException $exception) {
            $this->assertStringContainsString('Failed to copy file', $exception->getMessage());
        }
        $this->assertSame([], $mover->getDeclaredFileTargets());
        $this->assertSame([], $mover->getFilesAutoloaderTargets());

        unlink($blocker);
        $mover->movePackages($packages);
        $target = $this->targetPath($classes . 'example/lib/init.php');
        $this->assertFileExists($this->config->getWorkingDir() . $target);
        $this->assertSame(['example/lib' => ['init.php' => $target]], $mover->getDeclaredFileTargets());
        $this->assertSame([$target], $mover->getFilesAutoloaderTargets());
    }

    public function tearDown(): void
    {
        parent::tearDown();

        $dir = $this->testsWorkingDir;

        $it = new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator(
            $it,
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
        rmdir($dir);
        chdir(__DIR__);
    }
}
