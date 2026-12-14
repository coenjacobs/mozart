<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit\Config;

use CoenJacobs\Mozart\Config\Classmap;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\FilesHandler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ClassmapTest extends TestCase
{
    private string $workingDir;

    public function setUp(): void
    {
        parent::setUp();

        $this->workingDir = sys_get_temp_dir() . '/mozart_classmap_test_' . uniqid();
        mkdir($this->workingDir . '/vendor/fixture/package/src', 0777, true);

        file_put_contents(
            $this->workingDir . '/vendor/fixture/package/src/Duplicate.php',
            '<?php class Duplicate {}'
        );
        file_put_contents(
            $this->workingDir . '/vendor/fixture/package/src/OnlyOnce.php',
            '<?php class OnlyOnce {}'
        );
    }

    /**
     * A classmap entry can list a directory and a file inside that directory.
     * Both entries resolve to the same source file, which must be returned only
     * once by the classmap. See issue #89.
     */
    #[Test]
    public function it_returns_each_file_once_when_listed_as_directory_and_file(): void
    {
        // Prove the file-by-name entry matches the file inside the directory,
        // otherwise the combined classmap below would only exercise the path.
        $this->assertCount(1, $this->getClassmapFiles(['Duplicate.php']));

        $paths = $this->getRealPaths($this->getClassmapFiles(['src', 'Duplicate.php']));

        $this->assertCount(2, $paths);
        $this->assertSame(array_values(array_unique($paths)), $paths);
    }

    /**
     * @param string[] $classmap
     * @return array<string, \Symfony\Component\Finder\SplFileInfo>
     */
    private function getClassmapFiles(array $classmap): array
    {
        $package = new Package();
        $package->name = 'fixture/package';
        $package->directoryName = 'fixture/package';
        $package->setAutoload((object) ['classmap' => $classmap]);

        $autoloaders = $package->getAutoloaders();
        $this->assertInstanceOf(Classmap::class, $autoloaders[0]);

        $config = new Mozart();
        $config->setWorkingDir($this->workingDir);

        return $autoloaders[0]->getFiles(new FilesHandler($config));
    }

    /**
     * @param array<string, \Symfony\Component\Finder\SplFileInfo> $files
     * @return string[]
     */
    private function getRealPaths(array $files): array
    {
        return array_map(
            static fn ($file): string => $file->getRealPath(),
            array_values($files)
        );
    }

    public function tearDown(): void
    {
        parent::tearDown();

        if (!is_dir($this->workingDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workingDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }

        rmdir($this->workingDir);
    }
}
