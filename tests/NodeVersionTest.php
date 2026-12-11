<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function Deployer\nodeSupportsCorepack;

final class NodeVersionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function versions(): iterable
    {
        yield 'with v' => ['v26.13.1', true];
        yield 'without v' => ['26.13.1', true];
        yield 'trailing newline' => ["26.13.1\n", true];
        yield 'major only' => ['24', true];
        yield 'major.minor' => ['v24.1', true];
        yield '16.9 has Corepack' => ['16.9.0', true];
        yield '16.8 has none' => ['16.8.0', false];
        yield '14.19 has Corepack' => ['v14.19.0', true];
        yield '14.18 has none' => ['14.18.3', false];
        yield 'alias' => ['lts/*', false];
        yield 'node alias' => ['node', false];
    }

    #[DataProvider('versions')]
    public function testCorepackSupportFollowsTheNvmrcVersion(string $version, bool $expected): void
    {
        self::assertSame($expected, nodeSupportsCorepack($version));
    }
}
