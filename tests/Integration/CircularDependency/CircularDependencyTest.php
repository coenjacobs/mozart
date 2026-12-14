<?php

declare(strict_types=1);

namespace CoenJacobs\Mozart\Tests\Integration\CircularDependency;

use CoenJacobs\Mozart\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;

/**
 * Integration tests for packages that depend on each other.
 *
 * Since 4.3, web-token/jwt-library requires web-token/jwt-rsa15 and
 * web-token/jwt-unsecured, which both require web-token/jwt-library again.
 *
 * @see https://github.com/coenjacobs/mozart/issues/397
 */
#[RequiresPhp('>= 8.2')]
class CircularDependencyTest extends IntegrationTestCase
{
    #[Test]
    public function it_processes_packages_with_circular_dependencies(): void
    {
        $this->copyFixtures();
        $this->runComposerInstall();
        $result = $this->runMozart();

        $this->assertEquals(0, $result);

        $dependenciesDir = $this->testsWorkingDir . '/src/dependencies/Jose';
        $this->assertDirectoryExists($dependenciesDir . '/Component');
        $this->assertDirectoryExists($dependenciesDir . '/Rsa15');
        $this->assertDirectoryExists($dependenciesDir . '/Unsecured');
    }

    #[Test]
    public function it_replaces_references_in_both_directions_of_the_cycle(): void
    {
        $this->copyFixtures();
        $this->runComposerInstall();
        $result = $this->runMozart();

        $this->assertEquals(0, $result);

        // jwt-rsa15 -> jwt-library
        $rsa15 = file_get_contents(
            $this->testsWorkingDir . '/src/dependencies/Jose/Rsa15/KeyEncryption/RSA15.php'
        );
        $this->assertStringContainsString(
            'namespace Mozart\TestProject\Dependencies\Jose\Rsa15\KeyEncryption;',
            $rsa15
        );
        $this->assertStringContainsString(
            'use Mozart\TestProject\Dependencies\Jose\Component\Core\JWK;',
            $rsa15
        );

        // jwt-library -> jwt-rsa15
        $libraryRsa15 = file_get_contents(
            $this->testsWorkingDir . '/src/dependencies/Jose/Component/Encryption/Algorithm/KeyEncryption/RSA15.php'
        );
        $this->assertStringContainsString(
            'use Mozart\TestProject\Dependencies\Jose\Rsa15\KeyEncryption\RSA15 as Rsa15KeyEncryption;',
            $libraryRsa15
        );
        $this->assertStringNotContainsString('use Jose\Rsa15\\', $libraryRsa15);
    }
}
