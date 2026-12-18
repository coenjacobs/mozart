<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\VendorCleanup;

use CoenJacobs\Mozart\Console\Commands\Compose;
use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;

class VendorCleanupTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->copyFixtures();
        chdir($this->testsWorkingDir);

        // Process a shared dependency before the package whose files may be skipped.
        mkdir('vendor/example/shared/src', 0777, true);
        file_put_contents('vendor/example/shared/composer.json', json_encode([
            'name' => 'example/shared',
            'autoload' => ['psr-4' => ['Shared\\' => 'src/']],
        ]));
        file_put_contents('vendor/example/shared/src/init.php', '<?php namespace Shared;');
        mkdir('vendor/example/library');
    }

    private function configureLibrary(array $autoload): void
    {
        file_put_contents('vendor/example/library/composer.json', json_encode([
            'name' => 'example/library',
            'require' => ['example/shared' => '*'],
            'autoload' => (object) $autoload,
        ]));
    }

    public static function skippedFiles(): array
    {
        return [
            'all skipped' => [['.bootstrap.php'], '.bootstrap.php'],
            'one skipped' => [['init.php', '.bootstrap.php'], '.bootstrap.php'],
            'missing' => [['missing.php'], 'missing.php'],
        ];
    }

    #[Test]
    #[DataProvider('skippedFiles')]
    public function it_stops_before_deleting_any_package_when_a_file_was_skipped(array $files, string $skipped): void
    {
        $this->configureLibrary(['files' => $files]);
        // Finder skips dotfiles, reproducing #413 with an existing file on any platform.
        file_put_contents('vendor/example/library/.bootstrap.php', '<?php');
        file_put_contents('vendor/example/library/init.php', '<?php');

        $command = new CommandTester(new Compose());
        $this->assertSame(1, $command->execute([]));
        $this->assertStringContainsString('example/library', $command->getDisplay());
        $this->assertStringContainsString($skipped, $command->getDisplay());
        $this->assertFileExists('vendor/example/library/.bootstrap.php');
        $this->assertFileExists('vendor/example/shared/src/init.php');
        $this->assertFileExists('vendor-prefixed/Shared/init.php');
        if (in_array('init.php', $files, true)) {
            $this->assertFileExists('vendor-prefixed/example/library/init.php');
        }
    }

    #[Test]
    public function it_leaves_runs_with_vendor_cleanup_disabled_unchanged(): void
    {
        $config = json_decode(file_get_contents('composer.json'));
        $config->extra->mozart->delete_vendor_directories = false;
        file_put_contents('composer.json', json_encode($config));
        $this->configureLibrary(['files' => ['missing.php']]);

        $this->assertSame(0, $this->runMozart());
        $this->assertDirectoryExists('vendor/example/library');
        $this->assertDirectoryExists('vendor/example/shared');
    }

    #[Test]
    public function it_accepts_files_already_copied_by_other_autoloaders(): void
    {
        $this->configureLibrary([
            'psr-4' => ['Library\\' => 'src/'],
            'classmap' => ['init.php'],
            'files' => ['src/helpers.php', 'init.php', 'init.php'],
        ]);
        mkdir('vendor/example/library/src');
        file_put_contents('vendor/example/library/src/helpers.php', '<?php namespace Library;');
        file_put_contents('vendor/example/library/init.php', '<?php');

        $this->assertSame(0, $this->runMozart());
        $this->assertFileExists('vendor-prefixed/Library/helpers.php');
        $this->assertFileExists('vendor-prefixed/example/library/init.php');
        $this->assertDirectoryDoesNotExist('vendor/example/library');
    }

    #[Test]
    public function it_allows_packages_without_required_files(): void
    {
        $this->configureLibrary(['psr-4' => ['Library\\' => 'optional/'], 'files' => []]);

        $this->assertSame(0, $this->runMozart());
        $this->assertDirectoryDoesNotExist('vendor/example/library');
    }
}
