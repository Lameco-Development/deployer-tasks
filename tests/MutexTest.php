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
        self::assertFileDoesNotExist($this->dir . '/journal.lock');
    }

    public function testTheMutexHoldsWhereMkdirIsNotAtomic(): void
    {
        // uutils coreutils' mkdir (Ubuntu 26.04) checks for the path before creating it: two concurrent calls on one
        // path can both succeed.
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/mkdir', "#!/bin/sh\nfor a; do last=\$a; done\n[ -e \"\$last\" ] && exit 1\nsleep 0.2\nexec /bin/mkdir -p \"\$@\"\n");
        chmod($this->dir . '/bin/mkdir', 0755);
        $log = escapeshellarg($this->dir . '/log');
        $command = mutexCommand(
            escapeshellarg($this->dir . '/journal.lock'),
            'echo start >> ' . $log . '; sleep 0.3; echo end >> ' . $log,
        );

        $environment = ['PATH' => $this->dir . '/bin:' . getenv('PATH')];
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $processes[] = proc_open(['bash', '-c', $command], [], $pipes, null, $environment);
        }
        foreach ($processes as $process) {
            self::assertSame(0, proc_close($process));
        }

        self::assertSame(str_repeat("start\nend\n", 4), file_get_contents($this->dir . '/log'));
    }

    public function testAMutexLeftByAKilledRunIsTakenOverAfterFiveMinutes(): void
    {
        file_put_contents($this->dir . '/journal.lock', "killed-run\n");
        touch($this->dir . '/journal.lock', time() - 600);

        exec('bash -c ' . escapeshellarg(mutexCommand(escapeshellarg($this->dir . '/journal.lock'), 'echo ran')), $output, $status);

        self::assertSame(0, $status);
        self::assertSame(['ran'], $output);
    }

    public function testConcurrentTakeoversOfOneStaleMutexLeaveExactlyOneOwner(): void
    {
        file_put_contents($this->dir . '/journal.lock', "killed-run\n");
        touch($this->dir . '/journal.lock', time() - 600);
        $log = escapeshellarg($this->dir . '/log');
        $command = mutexCommand(
            escapeshellarg($this->dir . '/journal.lock'),
            'echo start >> ' . $log . '; sleep 0.3; echo end >> ' . $log,
        );

        $processes = [];
        for ($i = 0; $i < 8; $i++) {
            $processes[] = proc_open(['bash', '-c', $command], [], $pipes);
        }
        foreach ($processes as $process) {
            self::assertSame(0, proc_close($process));
        }

        self::assertSame(str_repeat("start\nend\n", 8), file_get_contents($this->dir . '/log'));
    }

    public function testARunReleasesOnlyAMutexItStillOwns(): void
    {
        // The run's mutex was taken over (it ran longer than five minutes); the new owner keeps it.
        exec('bash -c ' . escapeshellarg(mutexCommand(escapeshellarg($this->dir . '/journal.lock'), 'echo other > "$l"')), $output, $status);

        self::assertSame(0, $status);
        self::assertSame("other\n", (string) @file_get_contents($this->dir . '/journal.lock'));
    }
}
