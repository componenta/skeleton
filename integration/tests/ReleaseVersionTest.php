<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/functions.php';

final class ReleaseVersionTest extends TestCase
{
    public function testTheInstalledReleaseMatchesTheInventoryRegardlessOfTagPrefix(): void
    {
        verifyPlannedReleaseVersions(
            ['componenta/di' => ['version' => 'v6.0.0'], 'componenta/number' => ['version' => '1.0.0']],
            ['componenta/di' => ['version' => '6.0.0'], 'componenta/number' => ['version' => 'v1.0.0']],
        );

        $this->addToAssertionCount(1);
    }

    #[DataProvider('unexpectedReleases')]
    public function testAStableReleaseOutsideThePlanFailsTheIntegration(string $name, string $version, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        verifyPlannedReleaseVersions(
            [$name => ['version' => $version]],
            ['componenta/di' => ['version' => '6.0.1']],
        );
    }

    public static function unexpectedReleases(): iterable
    {
        yield 'older compatible release' => ['componenta/di', 'v6.0.0', 'Expected componenta/di 6.0.1, installed 6.0.0'];
        yield 'newer compatible release' => ['componenta/di', 'v6.0.2', 'Expected componenta/di 6.0.1, installed 6.0.2'];
        yield 'package missing from the plan' => ['componenta/number', '1.0.0', 'No planned release version for componenta/number'];
    }
}
