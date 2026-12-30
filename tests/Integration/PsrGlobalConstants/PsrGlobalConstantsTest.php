<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\PsrGlobalConstants;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PsrGlobalConstantsTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        chdir($this->testsWorkingDir);
        mkdir('vendor/composer', 0777, true);
        copy(dirname(__DIR__, 3) . '/vendor/composer/ClassLoader.php', 'vendor/composer/ClassLoader.php');
        mkdir('vendor/example/lib/src/Lib', 0777, true);
    }

    private function bundle(string $prefix, array $files, string $mapping = 'psr-4'): void
    {
        $path = $mapping === 'psr-4' ? 'src/Lib/' : 'src/';
        file_put_contents('vendor/example/lib/composer.json', json_encode([
            'name' => 'example/lib',
            'autoload' => [$mapping => ['Lib\\' => $path]],
        ]));
        foreach ($files as $file => $code) {
            file_put_contents('vendor/example/lib/src/Lib/' . $file, '<?php ' . $code);
        }

        file_put_contents('composer.json', json_encode([
            'name' => 'example/app',
            'require' => ['example/lib' => '*'],
            'extra' => ['mozart' => [
                'dep_namespace' => $prefix,
                'constant_prefix' => 'C_' . $prefix . '_',
                'dep_directory' => $prefix . '/deps/',
                'classmap_directory' => $prefix === 'Two' ? 'Two/deps/' : $prefix . '/classes/',
                'delete_vendor_directories' => false,
            ]],
        ]));
        $this->assertSame(0, $this->runMozart());
    }

    private function runPhp(string $script): string
    {
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($script) . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));
        return implode("\n", $out);
    }

    public static function mappings(): array
    {
        return [['psr-4'], ['psr-0']];
    }

    #[Test]
    #[DataProvider('mappings')]
    public function it_isolates_global_defines_in_either_load_order(string $mapping): void
    {
        foreach (['One', 'Two'] as $prefix) {
            $this->bundle($prefix, [
                'Consumer.php' => <<<'CODE'
                    namespace Lib;
                    class Consumer {
                        public static function read() {
                            return [PATTERN, \PATTERN, \defined('PATTERN'), constant('PATTERN'), \constant('GUARDED')];
                        }
                    }
                    CODE,
                'Provider.php' => <<<'CODE'
                    namespace Lib;
                    \define('PATTERN', __NAMESPACE__);
                    if (!defined('GUARDED')) { define('GUARDED', PATTERN); }
                    class Provider { public static function read() { return GUARDED; } }
                    CODE,
            ], $mapping);
        }

        foreach ([['One', 'Two'], ['Two', 'One']] as $order) {
            $script = '';
            foreach ($order as $prefix) {
                $script .= "require '$prefix/deps/autoload.php'; class_exists('$prefix\\Lib\\Provider');";
            }
            $script .= <<<'CODE'
                echo json_encode([
                    One\Lib\Provider::read(), Two\Lib\Provider::read(),
                    One\Lib\Consumer::read(), Two\Lib\Consumer::read(),
                    defined('PATTERN'), defined('GUARDED'), defined('C_One_PATTERN'), defined('C_Two_GUARDED')
                ]);
                CODE;
            $this->assertSame(json_encode([
                'One\Lib', 'Two\Lib',
                ['One\Lib', 'One\Lib', true, 'One\Lib', 'One\Lib'],
                ['Two\Lib', 'Two\Lib', true, 'Two\Lib', 'Two\Lib'],
                false, false, true, true,
            ]), $this->runPhp($script));
        }
    }

    #[Test]
    public function it_resolves_imported_functions_and_constants_without_chaining_prefixes(): void
    {
        $this->bundle('One', [
            'Provider.php' => <<<'CODE'
                namespace Lib;
                use function define as publish_value;
                publish_value('PATTERN', 'first');
                \define('C_One_PATTERN', 'second');
                class Provider {}
                CODE,
            'Consumer.php' => <<<'CODE'
                namespace Lib;
                use const PATTERN as IMPORTED;
                use const C_One_PATTERN;
                use function constant as get_value;
                use function defined as has_value;
                class Consumer {
                    public static function read() {
                        return [IMPORTED, C_One_PATTERN, get_value('PATTERN'), has_value('PATTERN'),
                            \PATTERN, PATTERN, defined('\PATTERN'), constant('\PATTERN')];
                    }
                }
                CODE,
        ]);

        $this->assertSame('first second first 1 first first 1 first', $this->runPhp(<<<'CODE'
            require 'One/deps/autoload.php';
            class_exists(One\Lib\Provider::class);
            echo implode(' ', One\Lib\Consumer::read());
            CODE));
    }

    #[Test]
    public function it_only_prefixes_the_name_in_reordered_named_arguments(): void
    {
        $this->bundle('One', [
            'Provider.php' => <<<'CODE'
                namespace Lib;
                \define(value: 'First', constant_name: 'PATTERN');
                define(value: 'PATTERN', constant_name: 'SECOND');
                $name = 'DYNAMIC';
                define(value: 'PATTERN', constant_name: $name);
                class Provider { public static function read() { return [PATTERN, SECOND]; } }
                CODE,
        ]);

        $this->assertSame('First PATTERN PATTERN First', $this->runPhp(<<<'CODE'
            require 'One/deps/autoload.php';
            echo implode(' ', One\Lib\Provider::read()), ' ', DYNAMIC, ' ', C_One_PATTERN;
            CODE));
    }

    #[Test]
    public function it_respects_namespace_declarations_imports_and_function_shadowing(): void
    {
        $this->bundle('One', [
            'Provider.php' => <<<'CODE'
                namespace Lib;
                define('PATTERN', 'global');
                define('Lib\Local\OTHER', 'namespaced');
                if (!defined('PHP_VERSION_ID')) { define('PHP_VERSION_ID', 1); }
                class Provider {}
                CODE,
            'Local.php' => <<<'CODE'
                namespace Lib\Local;
                const PATTERN = 'local';
                function define($key, $value) { return $key; }
                function defined($key) { return $key; }
                function constant($key) { return $key; }
                class Local {}
                CODE,
            'Reader.php' => <<<'CODE'
                namespace Lib\Local;
                class Reader {
                    const PATTERN = 'class';
                    public static function read() {
                        return [PATTERN, namespace\PATTERN, \PATTERN, self::PATTERN, OTHER,
                            define('PATTERN', 1), defined('PATTERN'), constant('PATTERN'), \constant('PATTERN')];
                    }
                }
                CODE,
            'Consumer.php' => <<<'CODE'
                namespace Lib;
                use const Lib\Local\PATTERN;
                use function Lib\Local\define;
                class Consumer {
                    public static function read() { return [PATTERN, \PATTERN, define('PATTERN', 1)]; }
                }
                CODE,
        ]);

        $this->assertSame('local local global class namespaced PATTERN PATTERN PATTERN global local global PATTERN', $this->runPhp(<<<'CODE'
            require 'One/deps/autoload.php';
            class_exists(One\Lib\Provider::class);
            class_exists(One\Lib\Local\Local::class);
            echo implode(' ', [...One\Lib\Local\Reader::read(), ...One\Lib\Consumer::read()]);
            CODE));
        $code = file_get_contents('One/deps/Lib/Provider.php');
        $this->assertStringContainsString("define('C_One_PATTERN'", $code);
        $this->assertStringContainsString("define('One\Lib\Local\OTHER'", $code);
        $this->assertStringContainsString("define('PHP_VERSION_ID'", $code);
    }
}
