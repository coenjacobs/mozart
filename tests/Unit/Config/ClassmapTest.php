<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit\Config;

use CoenJacobs\Mozart\Config\Classmap;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\FilesHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ClassmapTest extends TestCase
{
    private string $workingDir;
    private FilesHandler $filesHandler;

    public function setUp(): void
    {
        parent::setUp();

        $this->workingDir = sys_get_temp_dir() . '/mozart_classmap_test_' . uniqid();
        $config = new Mozart();
        $config->setClassmapDirectory('classes/');
        $config->setWorkingDir($this->workingDir);
        $this->filesHandler = new FilesHandler($config);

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

    public static function classmapTargets(): array
    {
        return [
            'directory' => [['src'], 'src/Duplicate.php', 'Duplicate.php'],
            'trailing slash' => [['src/'], 'src/Duplicate.php', 'Duplicate.php'],
            'nested file' => [['src/'], 'src/sub/Child.php', 'sub/Child.php'],
            'nested directory' => [['src/sub'], 'src/sub/Child.php', 'Child.php'],
            'individual file' => [['Root.php'], 'Root.php', 'Root.php'],
            'file by name' => [['Duplicate.php'], 'src/Duplicate.php', 'src/Duplicate.php'],
            'overlapping entries' => [['src', 'Duplicate.php'], 'src/Duplicate.php', 'Duplicate.php'],
            'separate entries' => [['src', 'Root.php'], 'Root.php', 'Root.php'],
        ];
    }

    #[Test]
    #[DataProvider('classmapTargets')]
    public function it_uses_the_scan_relative_path(array $entries, string $source, string $target): void
    {
        $package = $this->workingDir . '/vendor/fixture/package';
        mkdir($package . '/src/sub');
        file_put_contents($package . '/src/sub/Child.php', '<?php class Child {}');
        file_put_contents($package . '/Root.php', '<?php class Root {}');

        $classmap = $this->getClassmap($entries);
        $files = $classmap->getFiles($this->filesHandler);
        $file = $files[realpath($package . '/' . $source)];

        $this->assertSame(
            str_replace('/', DIRECTORY_SEPARATOR, 'classes/fixture/package/' . $target),
            $classmap->getTargetFilePath($file)
        );
    }

    /**
     * @param string[] $classmap
     * @return array<string, \Symfony\Component\Finder\SplFileInfo>
     */
    private function getClassmapFiles(array $classmap): array
    {
        return $this->getClassmap($classmap)->getFiles($this->filesHandler);
    }

    private function getClassmap(array $classmap): Classmap
    {
        $package = new Package();
        $package->name = 'fixture/package';
        $package->directoryName = 'fixture/package';
        $package->setAutoload((object) ['classmap' => $classmap]);

        $autoloaders = $package->getAutoloaders();
        $this->assertInstanceOf(Classmap::class, $autoloaders[0]);

        return $autoloaders[0];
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
