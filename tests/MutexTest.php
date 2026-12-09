<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\mutexCommand;

final class MutexTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lameco-mutex-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTwoOverlappingRunsDoNotInterleave(): void
    {
        $log = escapeshellarg($this->dir . '/log');
        $command = mutexCommand(
            escapeshellarg($this->dir . '/journal.lock'),
            'echo start >> ' . $log . '; sleep 1; echo end >> ' . $log,
        );

        $first = proc_open(['bash', '-c', $command], [], $pipes);
        usleep(200_000);
        $second = proc_open(['bash', '-c', $command], [], $pipes);
        self::assertSame(0, proc_close($first));
        self::assertSame(0, proc_close($second));

        self::assertSame("start\nend\nstart\nend\n", file_get_contents($this->dir . '/log'));
        self::assertDirectoryDoesNotExist($this->dir . '/journal.lock');
    }

    public function testAMutexLeftByAKilledRunIsTakenOverAfterFiveMinutes(): void
    {
        mkdir($this->dir . '/journal.lock');
        touch($this->dir . '/journal.lock', time() - 600);

        exec('bash -c ' . escapeshellarg(mutexCommand(escapeshellarg($this->dir . '/journal.lock'), 'echo ran')), $output, $status);

        self::assertSame(0, $status);
        self::assertSame(['ran'], $output);
    }
}
