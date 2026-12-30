<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Unit\Autoload;

use CoenJacobs\Mozart\Autoload\AutoloaderFileWriter;
use CoenJacobs\Mozart\Config\Mozart;
use CoenJacobs\Mozart\FilesHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class AutoloaderFileWriterTest extends TestCase
{
    public static function relativePaths(): array
    {
        return [
            'same directory' => ['deps/composer/', 'deps/composer', ''],
            'descendant' => ['deps', 'deps/pkg/File.php', 'pkg/File.php'],
            'parent directory' => ['deps/composer', 'deps/', '..'],
            'file in parent' => ['src/deps/composer', 'src/deps/file.php', '../file.php'],
            'sibling with common prefix' => ['src/deps/composer', 'src/deps-old/File.php', '../../deps-old/File.php'],
            'no shared directory' => ['src/deps/composer', 'classes/pkg/File.php', '../../../classes/pkg/File.php'],
            'project root' => ['src/deps/composer', '', '../../..'],
            'mixed separators' => ['src\\deps/composer\\', 'src//deps\\pkg/File.php', '../pkg/File.php'],
            'same drive' => ['C:\\plugin\\deps', 'c:/plugin/classes/File.php', '../classes/File.php'],
            'different drives' => ['C:\\plugin\\deps', 'D:\\classes\\File.php', 'D:/classes/File.php'],
        ];
    }

    #[Test]
    #[DataProvider('relativePaths')]
    public function it_computes_relative_paths(string $from, string $target, string $expected): void
    {
        $writer = new AutoloaderFileWriter($this->createStub(FilesHandler::class), 'deps/', 'testhash');

        $this->assertSame($expected, $writer->computeRelativePath($from, $target));
    }

    public static function dependencyDirectories(): array
    {
        return [
            'one level' => ['deps/', 'deps'],
            'nested' => ['src/deps/', 'src/deps'],
            'deeply nested' => ['build/plugin/src/deps/', 'build/plugin/src/deps'],
            'Windows separators' => ['src\\deps\\', 'src/deps'],
            'mixed and repeated separators' => ['build//src\\deps\\\\', 'build/src/deps'],
        ];
    }

    #[Test]
    #[DataProvider('dependencyDirectories')]
    public function it_resolves_generated_paths_at_each_depth(string $depDirectory, string $expectedDir): void
    {
        $workingDir = sys_get_temp_dir() . '/mozart_writer_' . uniqid();
        $config = new Mozart();
        $config->setWorkingDir($workingDir);
        $files = new FilesHandler($config);
        $writer = new AutoloaderFileWriter($files, $depDirectory, 'testhash');

        try {
            $writer->write(
                ['Plugin\\' => [$depDirectory]],
                ['Internal' => $depDirectory . 'pkg\\File.php', 'External' => 'classes\\pkg\\File.php'],
                ['bootstrap' => 'src\\deps-old//bootstrap.php']
            );

            $this->assertDirectoryExists($workingDir . '/' . $expectedDir . '/composer');
            $root = realpath($workingDir);
            $deps = realpath($workingDir . '/' . $expectedDir);
            $composer = $deps . '/composer/';
            $this->assertSame(['Plugin\\' => [$deps . '/']], require $composer . 'autoload_psr4.php');
            $this->assertSame(
                ['Internal' => $deps . '/pkg/File.php', 'External' => $root . '/classes/pkg/File.php'],
                require $composer . 'autoload_classmap.php'
            );
            $this->assertSame(
                ['bootstrap' => $root . '/src/deps-old/bootstrap.php'],
                require $composer . 'autoload_files.php'
            );

            $classmap = file_get_contents($composer . 'autoload_classmap.php');
            $this->assertStringContainsString("\$vendorDir . '/pkg/File.php'", $classmap);
            $this->assertStringContainsString("\$baseDir . '/classes/pkg/File.php'", $classmap);
        } finally {
            (new Filesystem())->remove($workingDir);
        }
    }
}
