<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Deployer\migrationDetectionCommand;

/**
 * Runs the generated shell command against a previous (live) and a new release directory.
 */
final class MigrationDetectionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lameco-detect-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/releases/1', 0777, true);
        mkdir($this->dir . '/releases/2', 0777, true);
        symlink('releases/1', $this->dir . '/current');
        symlink('releases/2', $this->dir . '/release');
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwx ' . escapeshellarg($this->dir) . '; rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function migrationFiles(): iterable
    {
        yield 'craft content migration' => ['craftcms', 'migrations/m261209_000000_x.php'];
        yield 'craft core migration' => ['craftcms', 'vendor/craftcms/cms/src/migrations/m261209_000000_x.php'];
        yield 'craft plugin migration' => ['craftcms', 'vendor/verbb/formie/src/migrations/m261209_000000_x.php'];
        yield 'craft plugin migration outside src' => ['craftcms', 'vendor/acme/plugin/migrations/m261209_000000_x.php'];
        yield 'craft plugin in a monorepo package' => ['craftcms', 'vendor/solspace/craft-freeform/packages/plugin/src/migrations/m261209_000000_x.php'];
        yield 'symfony migration' => ['symfony', 'migrations/Version20261209000000.php'];
        yield 'symfony older layout' => ['symfony', 'src/Migrations/Version20261209000000.php'];
        yield 'kunstmaan Symfony 3 layout' => ['kunstmaan', 'app/DoctrineMigrations/Version20261209000000.php'];
        yield 'symfony bundle migration' => ['symfony', 'vendor/acme/bundle/migrations/Version20261209000000.php'];
        yield 'symfony bundle migration in src' => ['kunstmaan', 'vendor/acme/bundle/src/Migrations/Version20261209000000.php'];
        yield 'laravel migration' => ['laravel', 'database/migrations/2026_12_09_000000_create_x_table.php'];
        yield 'laravel package migration' => ['laravel', 'vendor/spatie/laravel-permission/database/migrations/2026_12_09_000000_x.php'];
    }

    #[DataProvider('migrationFiles')]
    public function testANewMigrationFileIsYes(string $projectType, string $file): void
    {
        $this->put('1', dirname($file) . '/m000000_000000_old.php');
        $this->put('2', dirname($file) . '/m000000_000000_old.php');
        self::assertSame('no', $this->detect($projectType), 'same files');

        $this->put('2', $file);
        self::assertSame('yes', $this->detect($projectType));
    }

    public function testANewPackageWithMigrationsIsYes(): void
    {
        // A plugin installed with this release brings its install migration.
        $this->put('2', 'vendor/acme/new-plugin/src/migrations/Install.php');

        self::assertSame('yes', $this->detect('craftcms'));
    }

    public function testRemovedOrNonPhpFilesAreNo(): void
    {
        $this->put('1', 'migrations/m000000_000000_removed.php');
        $this->put('2', 'migrations/.gitkeep');
        $this->put('2', 'vendor/verbb/formie/src/migrations/plugins/Importer.php');
        $this->put('2', 'src/Entity/Migration.php');

        self::assertSame('no', $this->detect('craftcms'));
    }

    public function testAnotherProjectTypesDirectoriesDoNotCount(): void
    {
        $this->put('2', 'database/migrations/2026_12_09_000000_x.php');

        self::assertSame('no', $this->detect('craftcms'));
    }

    public function testUnknownWithoutAPreviousRelease(): void
    {
        unlink($this->dir . '/current');

        self::assertSame('unknown', $this->detect('craftcms'));
    }

    public function testUnknownWhenThePreviousReleaseIsTheNewOne(): void
    {
        unlink($this->dir . '/current');
        symlink('releases/2', $this->dir . '/current');

        self::assertSame('unknown', $this->detect('craftcms'));
    }

    public function testUnknownForAnUnreadableMigrationDirectory(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root reads every directory');
        }
        $this->put('1', 'migrations/m000000_000000_old.php');
        $this->put('2', 'migrations/m000000_000000_old.php');
        chmod($this->dir . '/releases/2/migrations', 0);
        self::assertSame('unknown', $this->detect('craftcms'), 'new release');

        chmod($this->dir . '/releases/2/migrations', 0755);
        chmod($this->dir . '/releases/1/migrations', 0);
        self::assertSame('unknown', $this->detect('craftcms'), 'previous release');
    }

    public function testUnknownForAnUnknownProjectType(): void
    {
        self::assertSame('unknown', $this->detect('wordpress'));
    }

    public function testAHomeRelativeDeployPathIsExpanded(): void
    {
        // deploy_path '~', as on most Laméco hosts: the shell must expand it.
        $this->put('2', 'migrations/m261209_000000_x.php');
        $command = migrationDetectionCommand('craftcms', '~/current', '~/release');

        exec('HOME=' . escapeshellarg($this->dir) . ' sh -c ' . escapeshellarg($command), $output, $status);

        self::assertSame(0, $status);
        self::assertSame(['yes'], $output);
    }

    public function testLeavesNothingBehind(): void
    {
        $this->put('2', 'migrations/m261209_000000_x.php');
        $before = $this->tree();

        $this->detect('craftcms');

        self::assertSame($before, $this->tree());
    }

    private function detect(string $projectType): string
    {
        $command = migrationDetectionCommand($projectType, $this->dir . '/current', $this->dir . '/release');
        exec('sh -c ' . escapeshellarg($command), $output, $status);
        self::assertSame(0, $status, 'the command itself never fails');

        return implode("\n", $output);
    }

    private function put(string $release, string $file): void
    {
        $path = $this->dir . '/releases/' . $release . '/' . $file;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, "<?php\n");
    }

    private function tree(): string
    {
        return (string) shell_exec('cd ' . escapeshellarg($this->dir) . ' && find . | sort');
    }
}
