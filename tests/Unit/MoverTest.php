<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit;

use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Mover;
use CoenJacobs\Mozart\PackageFactory;
use CoenJacobs\Mozart\PackageFinder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;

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

        $mozart = new Mozart();
        $this->config = $mozart->loadFromString(json_encode($configArgs));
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

        if (!file_exists($this->testsWorkingDir . $this->config->getDepDirectory())) {
            mkdir($this->testsWorkingDir . $this->config->getDepDirectory());
        }
        if (!file_exists($this->testsWorkingDir . $this->config->getClassmapDirectory())) {
            mkdir($this->testsWorkingDir . $this->config->getClassmapDirectory());
        }

        $this->assertDirectoryExists($this->testsWorkingDir . $this->config->getDepDirectory());
        $this->assertDirectoryExists($this->testsWorkingDir . $this->config->getClassmapDirectory());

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
