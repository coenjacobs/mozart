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

    public static function standaloneFiles(): iterable
    {
        foreach (['src/f.php', 'src\\f.php', './src/f.php', 'src//f.php'] as $entry) {
            yield $entry . ' with cleanup' => [$entry, true];
            yield $entry . ' without cleanup' => [$entry, false];
        }
    }

    #[Test]
    #[DataProvider('standaloneFiles')]
    public function it_loads_the_prefixed_helper_for_equivalent_paths(string $entry, bool $cleanup): void
    {
        $config = json_decode(file_get_contents('composer.json'));
        $config->extra->mozart->generate_autoloader = true;
        $config->extra->mozart->delete_vendor_directories = $cleanup;
        $config->extra->mozart->functions_prefix = 'example_';
        file_put_contents('composer.json', json_encode($config));
        mkdir('vendor/composer');
        copy(dirname(__DIR__, 3) . '/vendor/composer/ClassLoader.php', 'vendor/composer/ClassLoader.php');

        $this->configureLibrary(['files' => [$entry]]);
        mkdir('vendor/example/library/src');
        file_put_contents('vendor/example/library/src/f.php', '<?php function helper() { return "loaded"; }');
        file_put_contents('vendor/example/library/f.php', '<?php function unrelated() {}');

        $command = new CommandTester(new Compose());
        $this->assertSame(0, $command->execute([]), $command->getDisplay());
        $this->assertSame(!$cleanup, is_dir('vendor/example/library'));
        $this->assertFileExists('vendor-prefixed/example/library/src/f.php');
        $this->assertFileDoesNotExist('vendor-prefixed/example/library/f.php');

        // Load each generated autoloader in a fresh process to avoid sharing functions between cases.
        $script = 'require "vendor-prefixed/autoload.php"; echo example_helper();';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame(['loaded'], $output);
    }

    #[Test]
    public function it_verifies_mixed_separators_in_a_symlinked_package(): void
    {
        $this->configureLibrary(['files' => ['.\\src//./f.php']]);
        mkdir('vendor/example/library/src');
        file_put_contents('vendor/example/library/src/f.php', '<?php');
        rename('vendor/example/library', 'library');
        symlink($this->testsWorkingDir . '/library', 'vendor/example/library');

        try {
            $this->assertSame(0, $this->runMozart());
            $this->assertFileExists('vendor-prefixed/example/library/src/f.php');
            $this->assertFileExists('vendor/example/library/src/f.php');
        } finally {
            unlink('vendor/example/library');
        }
    }

    public static function skippedFiles(): array
    {
        return [
            'all skipped' => [['.bootstrap.php'], '.bootstrap.php'],
            'one skipped' => [['init.php', '.bootstrap.php'], '.bootstrap.php'],
            'missing' => [['missing.php'], 'missing.php'],
            'missing intermediate directory' => [['missing/../init.php'], 'missing/../init.php'],
            'trailing separator on file' => [['init.php/'], 'init.php/'],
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
    public function it_verifies_a_psr_copy_with_mixed_separators(): void
    {
        $this->configureLibrary([
            'psr-4' => ['Library\\' => './src\\utils//'],
            'files' => ['src//utils\\helpers.php'],
        ]);
        mkdir('vendor/example/library/src/utils', 0777, true);
        file_put_contents('vendor/example/library/src/utils/helpers.php', '<?php namespace Library;');

        $this->assertSame(0, $this->runMozart());
        $this->assertFileExists('vendor-prefixed/Library/helpers.php');
        $this->assertDirectoryDoesNotExist('vendor/example/library');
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
        $this->assertFileDoesNotExist('vendor-prefixed/autoload.php');
        $this->assertFileDoesNotExist('vendor-prefixed/composer/autoload_files.php');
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
