<?php

namespace CoenJacobs\Mozart\Tests\Unit\Autoload;

use CoenJacobs\Mozart\Config\Files;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\FilesHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\SplFileInfo;

class FilesAutoloaderTargetFileTest extends TestCase
{
    private string $testDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mozart_files_target_test_' . uniqid();
        mkdir($this->testDir, 0777, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->testDir)) {
            $this->removeDirectory($this->testDir);
        }
    }

    public static function windowsFileEntries(): array
    {
        return [
            'package root' => ['function.php', 'function.php'],
            'nested file' => ['src/getallheaders.php', 'src\\getallheaders.php'],
        ];
    }

    #[Test]
    #[DataProvider('windowsFileEntries')]
    public function it_matches_files_when_windows_real_paths_use_different_separators(
        string $entry,
        string $relativePath
    ): void {
        $config = new Mozart();
        $config->setWorkingDir('C:\\project');
        $package = new Package();
        $package->name = 'acme/pkg';
        $autoloader = new Files();
        $autoloader->setPackage($package);
        $autoloader->processConfig([$entry]);

        // Simulate Windows Finder results on Linux CI (issue #413).
        $realPath = 'C:\\project\\vendor\\acme\\pkg\\' . $relativePath;
        $file = $this->createStub(SplFileInfo::class);
        $file->method('getRealPath')->willReturn($realPath);
        $file->method('getRelativePathname')->willReturn($relativePath);
        $handler = $this->createStub(FilesHandler::class);
        $handler->method('getConfig')->willReturn($config);
        $handler->method('getFile')->willReturn(new \ArrayIterator([$file]));

        $this->assertSame([$realPath], array_keys($autoloader->getFiles($handler)));
    }

    #[Test]
    public function it_selects_only_the_declared_file_when_the_package_path_is_not_canonical(): void
    {
        $packageDir = $this->testDir . '/vendor/acme/pkg';
        mkdir($packageDir . '/src', 0777, true);
        file_put_contents($packageDir . '/helpers.php', '<?php');
        file_put_contents($packageDir . '/src/helpers.php', '<?php');

        $config = new Mozart();
        // realpath() drops the dot segment, just as it resolves a symlinked vendor directory.
        $config->setWorkingDir($this->testDir . '/.');
        $package = new Package();
        $package->name = 'acme/pkg';
        $autoloader = new Files();
        $autoloader->setPackage($package);
        $autoloader->processConfig(['src/helpers.php']);

        $files = $autoloader->getFiles(new FilesHandler($config));

        $this->assertSame([realpath($packageDir . '/src/helpers.php')], array_keys($files));
    }

    /**
     * Recursively remove a directory and its contents.
     */
    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
}
