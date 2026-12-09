<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Deployer\migrationCaptureCommand;
use function Deployer\migrationOutcomeCommand;

/**
 * Runs the generated shell commands, with output recorded from Craft 5, Doctrine Migrations 3 and Laravel 11.
 */
final class MigrationCaptureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lameco-capture-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function recordedOutputs(): iterable
    {
        yield 'craft, nothing to apply' => ['craftcms', "Checking for pending Craft and plugin migrations ...\nNo new migrations found. Your system is up to date.\n", 'no'];
        yield 'craft, applied' => ['craftcms', "Checking for pending Craft and plugin migrations ...\nTotal 2 new Craft migrations to be applied:\n    - m241001_000000_x\n    - m241002_000000_y\n\n*** applying m241001_000000_x\n*** applied m241001_000000_x (time: 0.012s)\n\n2 migrations were applied.\n\nMigrated up successfully.\n", 'yes'];
        yield 'craft, one applied' => ['craftcms', "1 migration was applied.\n", 'yes'];
        yield 'craft up, applied and project config' => ['craftcms', "Checking for pending migrations ...\nTotal 1 new content migration to be applied:\n\n1 migration was applied.\n\nMigrated up successfully.\nApplying changes from your project config files ... done\n", 'yes'];
        yield 'craft, unrecognised' => ['craftcms', "Craft is not installed yet.\n", 'unknown'];
        yield 'doctrine, up to date' => ['symfony', "\n [OK] Already at the latest version (\"DoctrineMigrations\\Version20261201101010\")\n\n", 'no'];
        yield 'doctrine, no migrations registered' => ['kunstmaan', "\n [WARNING] The version \"latest\" couldn't be reached, there are no registered migrations.\n\n", 'no'];
        yield 'doctrine, migrated' => ['symfony', "\n [notice] Migrating up to DoctrineMigrations\\Version20261209120000\n [notice] finished in 51.2ms, used 24M memory, 1 migrations executed, 3 sql queries\n\n [OK] Successfully migrated to version: DoctrineMigrations\\Version20261209120000\n\n", 'yes'];
        yield 'laravel, nothing' => ['laravel', "\n   INFO  Nothing to migrate.\n\n", 'no'];
        yield 'laravel, migrated' => ['laravel', "\n   INFO  Running migrations.\n\n  2026_12_09_000000_create_x_table ........ 12.3ms DONE\n\n", 'yes'];
    }

    #[DataProvider('recordedOutputs')]
    public function testJudgesTheCapturedOutput(string $projectType, string $output, string $expected): void
    {
        file_put_contents($this->dir . '/capture', "lameco-captured-command\n" . $output);

        self::assertSame($expected, $this->outcome($projectType));
        self::assertFileDoesNotExist($this->dir . '/capture');
    }

    public function testNothingCapturedIsUnknown(): void
    {
        // A redefined step that never ran {{bin/php}} (or a no-op): what it did is not known.
        self::assertSame('unknown', $this->outcome('craftcms'));
        file_put_contents($this->dir . '/capture', "No new migrations found.\n");
        self::assertSame('unknown', $this->outcome('craftcms'), 'output without the wrapper marker');
    }

    public function testAnyCommandThatAppliedMigrationsMakesItYes(): void
    {
        file_put_contents($this->dir . '/capture', "lameco-captured-command\nNo new migrations found.\nlameco-captured-command\n1 migration was applied.\n");

        self::assertSame('yes', $this->outcome('craftcms'));
    }

    public function testTheWrapperKeepsArgumentsStdoutAndExitCodeAndCapturesStdout(): void
    {
        $php = $this->fakePhp('echo "args: $*"; echo "to stderr" >&2; exit 3');
        $capture = $this->dir . '/capture';

        exec(migrationCaptureCommand($php, $capture) . ' craft "migrate/all" --interactive=0 2>' . escapeshellarg($this->dir . '/err'), $stdout, $status);

        self::assertSame(3, $status);
        self::assertSame(['args: craft migrate/all --interactive=0'], $stdout);
        self::assertSame("to stderr\n", file_get_contents($this->dir . '/err'));
        self::assertSame("lameco-captured-command\nargs: craft migrate/all --interactive=0\n", file_get_contents($capture));
        self::assertSame('0600', substr(sprintf('%o', fileperms($capture)), -4));
    }

    public function testTheWrapperRunsAPhpWithOptionsAndEnvironment(): void
    {
        $php = $this->fakePhp('echo "$LAMECO_E2E $*"');

        exec(migrationCaptureCommand('LAMECO_E2E=set ' . $php . ' -d memory_limit=-1', $this->dir . '/capture') . ' craft up', $stdout, $status);

        self::assertSame(0, $status);
        self::assertSame(['set -d memory_limit=-1 craft up'], $stdout);
    }

    public function testNoWrapperForAPhpWithShellSyntax(): void
    {
        self::assertNull(migrationCaptureCommand('cd /tmp && php', $this->dir . '/capture'));
        self::assertNull(migrationCaptureCommand('$(which php)', $this->dir . '/capture'));
    }

    private function outcome(string $projectType): string
    {
        return trim((string) shell_exec(migrationOutcomeCommand($projectType, $this->dir . '/capture')));
    }

    private function fakePhp(string $body): string
    {
        $path = $this->dir . '/php';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);

        return $path;
    }
}
