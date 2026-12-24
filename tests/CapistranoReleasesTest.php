<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\capistranoReleases;

final class CapistranoReleasesTest extends TestCase
{
    private const LOG = '{"release_name":"1"}' . "\n" . '{"release_name":"2"}' . "\n";

    public function testSelectsTimestampedReleasesThatDeployerDidNotLog(): void
    {
        self::assertSame(
            ['20251211142055', '20251211142145'],
            capistranoReleases(['1', '2', '20251211142055', '20251211142145'], self::LOG),
        );
    }

    public function testKeepsDeployerReleasesThatAreMissingFromTheLog(): void
    {
        self::assertSame([], capistranoReleases(['3', '41', 'stub', ''], self::LOG));
    }

    public function testKeepsTimestampedReleasesThatDeployerLogged(): void
    {
        self::assertSame([], capistranoReleases(['20261224130000'], '{"release_name":"20261224130000"}'));
    }

    public function testSelectsNothingWithoutAReadableLog(): void
    {
        self::assertSame([], capistranoReleases(['20251211142055'], ''));
        self::assertSame([], capistranoReleases(['20251211142055'], 'not json'));
    }
}
