<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\ClassmapDirectory;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;

class ClassmapDirectoryTest extends IntegrationTestCase
{
    #[Test]
    public function it_prefixes_classes_and_references_under_the_classmap_directory(): void
    {
        $this->copyFixtures();
        $package = $this->testsWorkingDir . '/vendor/ex/lib';
        mkdir($package . '/src/nested', 0777, true);
        file_put_contents($package . '/composer.json', json_encode([
            'name' => 'ex/lib',
            'autoload' => ['classmap' => ['src/']],
        ]));
        file_put_contents($package . '/src/f.php', '<?php class Example {}');
        file_put_contents($package . '/src/nested/child.php', '<?php class ChildExample extends Example {}');

        $this->assertSame(0, $this->runMozart());

        $target = $this->testsWorkingDir . '/classes/ex/lib';
        $this->assertDirectoryDoesNotExist($target . '/vendor');
        $this->assertStringContainsString('class Fixture_Example', file_get_contents($target . '/f.php'));
        $this->assertStringContainsString(
            'class Fixture_ChildExample extends Fixture_Example',
            file_get_contents($target . '/nested/child.php')
        );
    }
}
