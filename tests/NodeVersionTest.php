<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function Deployer\nodeSupportsCorepack;
use function Deployer\nvmrcVersion;

final class NodeVersionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function versions(): iterable
    {
        yield 'later majors support it' => ['v26.13.1', true];
        yield '16.9 supports it' => ['v16.9.0', true];
        yield '16.8 does not' => ['v16.8.0', false];
        yield '14.19 supports it' => ['v14.19.0', true];
        yield '14.18 does not' => ['v14.18.3', false];
    }

    #[DataProvider('versions')]
    public function testCorepackSupportFollowsTheNodeVersion(string $version, bool $expected): void
    {
        self::assertSame($expected, nodeSupportsCorepack($version));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nvmrcFiles(): iterable
    {
        yield 'plain' => ["v26.13.1\n", 'v26.13.1'];
        yield 'CRLF' => ["26.13.1\r\n", '26.13.1'];
        yield 'comment first' => ["# pinned for the build\n\nlts/*\n", 'lts/*'];
        yield 'several lines' => ["24\n# later: 26\n26\n", '24'];
        yield 'only comments' => ["# none\n", ''];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('nvmrcFiles')]
    public function testNvmrcVersionIsTheFirstLineThatIsNotAComment(string $contents, string $expected): void
    {
        self::assertSame($expected, nvmrcVersion($contents));
    }
}
