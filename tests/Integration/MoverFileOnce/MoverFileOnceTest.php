<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\MoverFileOnce;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;

class MoverFileOnceTest extends IntegrationTestCase
{
    /**
     * The override matches ContainerInterface.php by name and through src/.
     * ClassmapTest checks deduplication directly because Mover skips repeated
     * source paths and Flysystem can overwrite an existing destination.
     *
     * @see https://github.com/coenjacobs/mozart/issues/89
     */
    #[Test]
    public function it_bundles_a_file_matched_by_both_classmap_entries(): void
    {
        $this->copyFixtures();
        $this->runComposerInstall();
        $result = $this->runMozart();

        $this->assertSame(0, $result);

        $map = require $this->testsWorkingDir . '/lib/packages/composer/autoload_classmap.php';
        $this->assertArrayHasKey('Psr\\Container\\ContainerInterface', $map);

        $file = $map['Psr\\Container\\ContainerInterface'];
        $this->assertFileExists($file);
        $this->assertStringStartsWith($this->testsWorkingDir . '/lib/classes/psr/container/', $file);
    }
}
