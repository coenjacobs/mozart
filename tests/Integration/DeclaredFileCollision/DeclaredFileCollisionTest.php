<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\DeclaredFileCollision;

use CoenJacobs\Mozart\Console\Commands\Compose;
use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;

class DeclaredFileCollisionTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->copyFixtures();
        chdir($this->testsWorkingDir);
        mkdir('vendor/composer', 0777, true);
        copy(dirname(__DIR__, 3) . '/vendor/composer/ClassLoader.php', 'vendor/composer/ClassLoader.php');
    }

    private function installPackage(string $name, array $autoload, array $paths): void
    {
        $dir = 'vendor/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.json', json_encode(['name' => $name, 'autoload' => $autoload]));
        foreach ($paths as $path) {
            $file = $dir . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, "<?php return '$name/$path';");
        }
    }

    private function assertCollision(string $destination, string $source, ?string $other = null): void
    {
        $command = new CommandTester(new Compose());
        $this->assertSame(1, $command->execute([]), $command->getDisplay());
        $message = str_replace('\\', '/', $command->getDisplay());
        $this->assertStringContainsString('autoload.files', $message);
        $this->assertStringContainsString('vendor-prefixed/' . $destination, $message);
        $this->assertStringContainsString($source, $message);
        $this->assertFileExists('vendor/' . $source);
        $this->assertStringContainsString($other ?? 'generated autoloader', $message);
        if ($other !== null) {
            $this->assertFileExists('vendor/' . $other);
        }
    }

    #[Test]
    #[TestWith([['src/', 'lib/']])]
    #[TestWith([['lib/', 'src/']])]
    public function it_stops_before_overwriting_either_source_in_a_psr_array(array $paths): void
    {
        $this->installPackage('example/library', [
            'psr-4' => ['Lib\\' => $paths],
            'files' => ['src/f.php'],
        ], ['src/f.php', 'lib/f.php']);

        $this->assertCollision('Lib/f.php', 'example/library/src/f.php', 'example/library/lib/f.php');
        $this->assertFileEquals('vendor/example/library/' . $paths[0] . 'f.php', 'vendor-prefixed/Lib/f.php');
    }

    #[Test]
    public function it_detects_equivalent_targets_across_packages_and_autoloaders_without_cleanup(): void
    {
        $config = json_decode(file_get_contents('composer.json'));
        $config->require->{'example/other'} = '*';
        $config->extra = ['mozart' => [
            'classmap_directory' => 'vendor-prefixed//./stage/../',
            'delete_vendor_directories' => false,
        ]];
        file_put_contents('composer.json', json_encode($config));
        $this->installPackage('example/library', [
            'psr-4' => ['example\\other\\' => 'src/'],
        ], ['src/f.php']);
        $this->installPackage('example/other', [
            'classmap' => ['lib/'],
            'files' => ['lib/f.php'],
        ], ['lib/f.php']);

        $this->assertCollision('example/other/f.php', 'example/library/src/f.php', 'example/other/lib/f.php');
        $this->assertFileEquals('vendor/example/library/src/f.php', 'vendor-prefixed/example/other/f.php');
    }

    #[Test]
    #[TestWith(['autoload.php', 'src/'])]
    #[TestWith(['autoload.php/start.php', 'src/'])]
    #[TestWith(['composer/ClassLoader.php', 'src/'])]
    #[TestWith(['composer/sub/start.php', 'src'])]
    public function it_protects_declarations_from_autoloader_generation(string $path, string $root): void
    {
        $this->installPackage('example/library', [
            'psr-4' => ['' => $root],
            'files' => ['src/' . $path],
        ], ['src/' . $path]);

        $this->assertCollision($path, 'example/library/src/' . $path);
        $this->assertFileDoesNotExist('vendor-prefixed/composer/autoload_real.php');
    }

    #[Test]
    public function it_allows_reserved_paths_when_generation_is_disabled(): void
    {
        $config = json_decode(file_get_contents('composer.json'));
        $config->extra = ['mozart' => ['generate_autoloader' => false]];
        file_put_contents('composer.json', json_encode($config));
        $paths = ['src/autoload.php', 'src/composer/ClassLoader.php'];
        $this->installPackage('example/library', ['psr-4' => ['' => 'src/'], 'files' => $paths], $paths);

        $this->assertSame(0, $this->runMozart());
        $this->assertSame('example/library/src/autoload.php', require 'vendor-prefixed/autoload.php');
        $this->assertSame(
            'example/library/src/composer/ClassLoader.php',
            require 'vendor-prefixed/composer/ClassLoader.php'
        );
        $this->assertDirectoryDoesNotExist('vendor/example/library');
    }

    #[Test]
    public function it_leaves_overlaps_between_undeclared_files_unchanged(): void
    {
        $this->installPackage('example/library', [
            'psr-4' => ['Lib\\' => ['src/', 'lib/']],
            'files' => ['src/start.php'],
        ], ['src/start.php', 'src/f.php', 'lib/f.php']);

        $this->assertSame(0, $this->runMozart());
        $this->assertSame('example/library/lib/f.php', require 'vendor-prefixed/Lib/f.php');
        $this->assertSame('example/library/src/start.php', require 'vendor-prefixed/Lib/start.php');
    }

    #[Test]
    public function it_allows_repeated_sources_and_same_basenames_at_distinct_targets(): void
    {
        $this->installPackage('example/library', [
            'psr-4' => ['Lib\\' => 'src/', 'composerExtra\\' => 'lib/'],
            'classmap' => ['src/'],
            'files' => ['src/f.php', './src/f.php', 'lib/f.php'],
        ], ['src/f.php', 'lib/f.php']);

        $this->assertSame(0, $this->runMozart());
        $this->assertSame('example/library/src/f.php', require 'vendor-prefixed/Lib/f.php');
        $this->assertSame('example/library/lib/f.php', require 'vendor-prefixed/composerExtra/f.php');
        $this->assertDirectoryDoesNotExist('vendor/example/library');
    }
}
