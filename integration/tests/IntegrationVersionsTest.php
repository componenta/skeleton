<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/functions.php';

final class IntegrationVersionsTest extends TestCase
{
    public function testSharedWebGraphUsesTheInstallerPolicyConstraintWithoutOverrides(): void
    {
        $inventory = readJson(dirname(__DIR__) . '/sources.json');
        $sources = inventorySources($inventory);
        $root = stringMap(readJson(dirname(__DIR__, 2) . '/composer.json')['require'], 'require');
        $overrides = sourcePresetRequirements($inventory)['web'];

        self::assertSame('^5.0', $root['componenta/cqrs-policy']);
        self::assertSame([], $overrides);
        self::assertSame($root, sourceRequirements($root, $sources, $overrides));
    }

    public function testASourceOverrideMustTargetADirectPublishedDependency(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('componenta/clock');
        sourceRequirements(['componenta/clock' => '^2.0'], ['componenta/clock' => ['version' => '2.1.0']], ['componenta/clock']);
    }

    public function testTheStandaloneGraphUsesProjectedVersionsForRuntimeAndRootDevDependenciesOnly(): void
    {
        $manifest = [
            'require' => ['componenta/app' => '^6.0', 'php' => '^8.5.13'],
            'require-dev' => ['componenta/clock' => '^2.0', 'phpunit/phpunit' => '^12.0'],
        ];
        $sources = [
            'componenta/app' => ['version' => '6.0.1'],
            'componenta/config' => ['version' => '4.1.0', 'presetRelease' => ['version' => '4.0.0']],
            'componenta/clock' => ['version' => '2.1.0'],
            'componenta/queue' => ['version' => '1.1.0'],
        ];
        $packages = [
            'componenta/app' => [
                'require' => ['componenta/config' => '^4.1'],
                'require-dev' => ['componenta/queue' => '^1.1'],
            ],
            'componenta/config' => ['require' => ['psr/container' => '^2.0']],
            'componenta/clock' => [],
            'componenta/queue' => [],
        ];

        self::assertSame([
            'componenta/app' => '6.0.1',
            'componenta/clock' => '2.1.0',
            'componenta/config' => '4.1.0',
        ], integrationVersions($manifest, $sources, $packages));
    }

    public function testAnExplicitCompatibilityPinAppliesOnlyToTheSelectedPackage(): void
    {
        $manifest = ['require' => ['componenta/clock' => '^2.0', 'componenta/config' => '^4.1']];
        $sources = ['componenta/clock' => ['version' => '2.1.0'], 'componenta/config' => ['version' => '4.1.0']];
        $packages = ['componenta/clock' => [], 'componenta/config' => []];

        self::assertSame(
            ['componenta/clock' => '2.0.0', 'componenta/config' => '4.1.0'],
            integrationVersions($manifest, $sources, $packages, ['componenta/clock' => '2.0.0']),
        );
    }

    public function testAnUnlistedDependencyCannotDisappearFromTheMap(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('componenta/clock');
        integrationVersions(['require' => ['componenta/clock' => '^2.0']], [], []);
    }

    public function testAnOverrideForAnUnusedPackageFailsInsteadOfBecomingAStaleException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('componenta/clock');
        integrationVersions([], [], [], ['componenta/clock' => '2.0.0']);
    }
}
