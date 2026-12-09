<?php

declare(strict_types=1);

namespace Deployer\Tests;

use Lameco\DeployerTasks\HostProbe\ProbeFailure;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Lameco\DeployerTasks\HostProbe\dbIdentity;
use function Lameco\DeployerTasks\HostProbe\dbState;
use function Lameco\DeployerTasks\HostProbe\dbStateLines;
use function Lameco\DeployerTasks\HostProbe\extractErrorSignatures;
use function Lameco\DeployerTasks\HostProbe\logBaseline;
use function Lameco\DeployerTasks\HostProbe\parseDotenv;
use function Lameco\DeployerTasks\HostProbe\resolveDbConnection;

final class HostProbeTest extends TestCase
{
    private const string SECRET = 'fake-secret-Zq81';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lameco-probe-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testDotenvHandlesQuotesExportCommentsAndInterpolation(): void
    {
        $env = parseDotenv(implode("\n", [
            '# comment',
            'export CRAFT_DB_USER=craft',
            'CRAFT_DB_PASSWORD="p#ss \"quoted\""',
            "CRAFT_DB_DATABASE='lit\${X}'",
            'CRAFT_DB_SERVER=db.local # inline comment',
            'CRAFT_DB_PORT=',
            'BASE=site',
            'CRAFT_DB_TABLE_PREFIX=${BASE}',
        ]));

        self::assertSame([
            'CRAFT_DB_USER' => 'craft',
            'CRAFT_DB_PASSWORD' => 'p#ss "quoted"',
            'CRAFT_DB_DATABASE' => 'lit${X}',
            'CRAFT_DB_SERVER' => 'db.local',
            'CRAFT_DB_PORT' => '',
            'BASE' => 'site',
            'CRAFT_DB_TABLE_PREFIX' => 'site',
        ], $env);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: ?array<string, mixed>, 2: string, 3: string, 4: string}>
     */
    public static function connections(): iterable
    {
        yield 'empty driver, server and port fall back like Craft' => [
            ['CRAFT_DB_DRIVER' => '', 'CRAFT_DB_SERVER' => '', 'CRAFT_DB_PORT' => '', 'CRAFT_DB_DATABASE' => 'site', 'CRAFT_DB_USER' => 'u'],
            null,
            'mysql:host=;dbname=site;port=3306',
            'mysql',
            '',
        ];
        yield 'table prefix without trailing underscore' => [
            ['CRAFT_DB_SERVER' => 'DB.local', 'CRAFT_DB_PORT' => '3307', 'CRAFT_DB_DATABASE' => 'site', 'CRAFT_DB_TABLE_PREFIX' => 'craft'],
            null,
            'mysql:host=db.local;dbname=site;port=3307',
            'mysql',
            'craft_',
        ];
        yield 'unix socket' => [
            ['CRAFT_DB_UNIX_SOCKET' => '/run/mysqld/mysqld.sock', 'CRAFT_DB_DATABASE' => 'site'],
            null,
            'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=site',
            'mysql',
            '',
        ];
        yield 'explicit DSN' => [
            ['CRAFT_DB_DSN' => 'pgsql:host=pg;dbname=site;port=5433', 'CRAFT_DB_TABLE_PREFIX' => 'cr_'],
            null,
            'pgsql:host=pg;dbname=site;port=5433',
            'pgsql',
            'cr_',
        ];
        yield 'URL wins over the separate settings' => [
            ['CRAFT_DB_URL' => 'mysql://u:p@db.example:3308/shop', 'CRAFT_DB_SERVER' => 'ignored', 'CRAFT_DB_DATABASE' => 'ignored'],
            null,
            'mysql:host=db.example;port=3308;dbname=shop',
            'mysql',
            '',
        ];
        yield 'Craft 3 DB_ variables when no CRAFT_DB_ variable is set' => [
            ['DB_DRIVER' => 'mysql', 'DB_SERVER' => 'localhost', 'DB_DATABASE' => 'old', 'DB_TABLE_PREFIX' => 'c3'],
            null,
            'mysql:host=localhost;dbname=old;port=3306',
            'mysql',
            'c3_',
        ];
        yield 'environment overrides config/db.php' => [
            ['CRAFT_DB_DATABASE' => 'from_env'],
            ['server' => 'file-host', 'database' => 'from_file', 'tablePrefix' => 'f'],
            'mysql:host=file-host;dbname=from_env;port=3306',
            'mysql',
            'f_',
        ];
        yield 'multi-environment config/db.php' => [
            ['CRAFT_ENVIRONMENT' => 'production'],
            ['*' => ['server' => 'any', 'database' => 'site'], 'production' => ['server' => 'prod']],
            'mysql:host=prod;dbname=site;port=3306',
            'mysql',
            '',
        ];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, mixed>|null $fileConfig
     */
    #[DataProvider('connections')]
    public function testResolvesTheConnectionCraftWouldUse(array $env, ?array $fileConfig, string $dsn, string $driver, string $prefix): void
    {
        $connection = resolveDbConnection($env, $fileConfig);

        self::assertSame($dsn, $connection['dsn']);
        self::assertSame($driver, $connection['driver']);
        self::assertSame($prefix, $connection['prefix']);
    }

    public function testRefusesAnUnsafeTablePrefix(): void
    {
        $this->expectException(ProbeFailure::class);

        resolveDbConnection(['CRAFT_DB_DATABASE' => 'site', 'CRAFT_DB_TABLE_PREFIX' => 'x`; DROP'], null);
    }

    public function testRefusesWhenNoDatabaseIsConfigured(): void
    {
        // A release without .env: connecting with defaults would reach whatever server listens locally.
        $this->expectException(ProbeFailure::class);

        resolveDbConnection([], null);
    }

    public function testRefusesAnUnsupportedDriver(): void
    {
        $this->expectException(ProbeFailure::class);

        resolveDbConnection(['CRAFT_DB_DRIVER' => 'oracle', 'CRAFT_DB_DATABASE' => 'site'], null);
    }

    public function testDbStateLinesReadCraftTables(): void
    {
        $pdo = $this->craftDatabase('sqlite::memory:', 'craft_');

        self::assertSame([
            "migration\tcontent\t1\tm261201_000000_c",
            "migration\tcraft\t2\tm241001_000000_x",
            "craft\t5.0.0.20",
            "plugin\tformie\t2.1.0",
            "projectconfig\t" . hash('sha256', "a=1\nb=2\n"),
            "content\t2\t11\t2026-12-09 10:00:00",
        ], dbStateLines($pdo, 'sqlite', 'craft_'));
    }

    public function testProjectConfigHashCoversEveryRow(): void
    {
        $pdo = $this->craftDatabase('sqlite::memory:', '');
        $before = dbStateLines($pdo, 'sqlite', '');
        $pdo->exec("UPDATE projectconfig SET value = '3' WHERE path = 'b'");

        self::assertNotSame($before[4], dbStateLines($pdo, 'sqlite', '')[4]);
    }

    public function testDbStateReadsTheReleaseEnvAndNeverPrintsTheSecret(): void
    {
        $this->craftDatabase('sqlite:' . $this->dir . '/craft.sqlite', '');
        file_put_contents($this->dir . '/.env', "CRAFT_DB_DSN=sqlite:{$this->dir}/craft.sqlite\nCRAFT_DB_USER=craft\nCRAFT_DB_PASSWORD=" . self::SECRET . "\n");

        $output = dbState($this->dir, []);

        self::assertStringContainsString("craft\t5.0.0.20", $output);
        self::assertStringNotContainsString(self::SECRET, $output);
    }

    public function testUnreachableDatabaseIsUnmeasuredWithoutTheSecret(): void
    {
        file_put_contents($this->dir . '/.env', "CRAFT_DB_DSN=\"mysql:host=127.0.0.1;port=1;dbname=x\"\nCRAFT_DB_USER=craft\nCRAFT_DB_PASSWORD=" . self::SECRET . "\n");

        $output = dbState($this->dir, []);

        self::assertStringStartsWith("unmeasured\t", $output);
        self::assertStringNotContainsString(self::SECRET, $output);
    }

    public function testFailingDbConfigFileIsUnmeasuredWithoutItsMessage(): void
    {
        file_put_contents($this->dir . '/.env', 'CRAFT_DB_PASSWORD=' . self::SECRET . "\n");
        file_put_contents($this->dir . '/config/db.php', '<?php throw new RuntimeException("bad password " . getenv("CRAFT_DB_PASSWORD"));');

        $output = dbState($this->dir, []);

        self::assertStringStartsWith("unmeasured\t", $output);
        self::assertStringNotContainsString(self::SECRET, $output);
    }

    public function testOutputOfAFailingDbConfigFileNeverLeavesTheProbe(): void
    {
        file_put_contents($this->dir . '/.env', 'CRAFT_DB_PASSWORD=' . self::SECRET . "\n");
        file_put_contents(
            $this->dir . '/config/db.php',
            '<?php echo "password: " . getenv("CRAFT_DB_PASSWORD"); throw new RuntimeException(getenv("CRAFT_DB_PASSWORD"));',
        );

        self::assertSame("unmeasured\tconfig/db.php could not be evaluated\n", $this->runProbe('db-state', $this->dir));
    }

    public function testOutputOfTheAutoloaderAndShutdownFunctionsNeverLeavesTheProbe(): void
    {
        $this->craftDatabase('sqlite:' . $this->dir . '/craft.sqlite', '');
        file_put_contents($this->dir . '/.env', "CRAFT_DB_DSN=sqlite:{$this->dir}/craft.sqlite\nCRAFT_DB_PASSWORD=" . self::SECRET . "\n");
        mkdir($this->dir . '/vendor');
        file_put_contents(
            $this->dir . '/vendor/autoload.php',
            '<?php echo getenv("CRAFT_DB_PASSWORD"); register_shutdown_function(function () { echo getenv("CRAFT_DB_PASSWORD"); });',
        );
        file_put_contents(
            $this->dir . '/config/db.php',
            '<?php print getenv("CRAFT_DB_PASSWORD"); return ["dsn" => getenv("CRAFT_DB_DSN"), "password" => getenv("CRAFT_DB_PASSWORD")];',
        );

        $output = $this->runProbe('db-state', $this->dir);

        self::assertMatchesRegularExpression("/^identity\\t[0-9a-f]{64}\\nmigration\\t/", $output);
        self::assertStringContainsString("craft\t5.0.0.20\n", $output);
        self::assertStringNotContainsString(self::SECRET, $output);
    }

    public function testDirectWritesOfProjectCodeToStdoutAndStderrNeverLeaveTheProbe(): void
    {
        file_put_contents($this->dir . '/.env', 'CRAFT_DB_PASSWORD=' . self::SECRET . "\n");
        file_put_contents(
            $this->dir . '/config/db.php',
            '<?php fwrite(STDOUT, "password: " . getenv("CRAFT_DB_PASSWORD") . "\n"); fwrite(STDERR, getenv("CRAFT_DB_PASSWORD") . "\n");'
            . ' throw new RuntimeException(getenv("CRAFT_DB_PASSWORD"));',
        );

        [$stdout, $stderr] = $this->runProbeWithStderr('db-state', $this->dir);

        self::assertSame("unmeasured\tconfig/db.php could not be evaluated\n", $stdout);
        self::assertStringNotContainsString(self::SECRET, $stderr);
    }

    public function testDirectWritesOfAWorkingDbConfigFileNeverLeaveTheProbe(): void
    {
        $this->craftDatabase('sqlite:' . $this->dir . '/craft.sqlite', '');
        file_put_contents($this->dir . '/.env', "CRAFT_DB_DSN=sqlite:{$this->dir}/craft.sqlite\nCRAFT_DB_PASSWORD=" . self::SECRET . "\n");
        file_put_contents(
            $this->dir . '/config/db.php',
            '<?php fwrite(STDOUT, getenv("CRAFT_DB_PASSWORD")); fwrite(STDERR, getenv("CRAFT_DB_PASSWORD"));'
            . ' return ["dsn" => getenv("CRAFT_DB_DSN"), "password" => getenv("CRAFT_DB_PASSWORD")];',
        );

        [$stdout, $stderr] = $this->runProbeWithStderr('db-state', $this->dir);

        self::assertStringContainsString("craft\t5.0.0.20\n", $stdout);
        self::assertStringNotContainsString(self::SECRET, $stdout . $stderr);
    }

    public function testDbStateNamesTheEffectiveDatabaseWithoutItsCredentials(): void
    {
        foreach (['a', 'b'] as $name) {
            mkdir($this->dir . '/' . $name);
            $this->craftDatabase('sqlite:' . $this->dir . '/' . $name . '/craft.sqlite', '');
        }
        $identity = function (string $env): string {
            file_put_contents($this->dir . '/.env', $env);
            $output = dbState($this->dir, []);
            self::assertMatchesRegularExpression('/^identity\t[0-9a-f]{64}$/m', $output);
            preg_match('/^identity\t(\S+)$/m', $output, $match);

            return $match[1];
        };

        $a = $identity("CRAFT_DB_DSN=sqlite:{$this->dir}/a/craft.sqlite\nCRAFT_DB_USER=craft\nCRAFT_DB_PASSWORD=" . self::SECRET . "\n");
        $sameWithOtherCredentials = $identity("CRAFT_DB_DSN=sqlite:{$this->dir}/a/craft.sqlite\nCRAFT_DB_USER=other\nCRAFT_DB_PASSWORD=other\n");
        $otherFile = $identity("CRAFT_DB_DSN=sqlite:{$this->dir}/b/craft.sqlite\n");

        self::assertSame($a, $sameWithOtherCredentials);
        self::assertNotSame($a, $otherFile);
    }

    public function testDbIdentityCoversHostPortDatabaseSchemaAndPrefix(): void
    {
        $base = ['CRAFT_DB_SERVER' => 'db1', 'CRAFT_DB_DATABASE' => 'craft', 'CRAFT_DB_DRIVER' => 'pgsql', 'CRAFT_DB_PASSWORD' => 'x'];
        $identity = fn (array $env): string => dbIdentity(resolveDbConnection($env, null));
        $reference = $identity($base);

        self::assertSame($reference, $identity([...$base, 'CRAFT_DB_PASSWORD' => 'y', 'CRAFT_DB_USER' => 'z']));
        foreach ([
            ['CRAFT_DB_SERVER' => 'db2'],
            ['CRAFT_DB_PORT' => '5433'],
            ['CRAFT_DB_DATABASE' => 'craft2'],
            ['CRAFT_DB_SCHEMA' => 'other'],
            ['CRAFT_DB_TABLE_PREFIX' => 'c3'],
        ] as $change) {
            self::assertNotSame($reference, $identity([...$base, ...$change]), (string) json_encode($change));
        }
    }

    public function testUnprintableValuesInCraftTablesAreNotPassedOn(): void
    {
        $pdo = $this->craftDatabase('sqlite:' . $this->dir . '/craft.sqlite', '');
        $pdo->exec("UPDATE plugins SET handle = 'formie' || char(10) || 'injected'");
        file_put_contents($this->dir . '/.env', "CRAFT_DB_DSN=sqlite:{$this->dir}/craft.sqlite\n");

        self::assertStringStartsWith("unmeasured\t", dbState($this->dir, []));
    }

    public function testDbConfigFileSeesTheReleaseEnv(): void
    {
        $this->craftDatabase('sqlite:' . $this->dir . '/craft.sqlite', 'c3_');
        file_put_contents($this->dir . '/.env', "LAMECO_TEST_DSN=sqlite:{$this->dir}/craft.sqlite\n");
        file_put_contents($this->dir . '/config/db.php', "<?php return ['dsn' => getenv('LAMECO_TEST_DSN'), 'tablePrefix' => 'c3'];");

        self::assertStringContainsString("craft\t5.0.0.20", dbState($this->dir, []));
    }

    public function testErrorSignaturesUseExceptionClassAndReleaseIndependentLocation(): void
    {
        $log = implode("\n", [
            '2026-12-09 13:55:22 [web.ERROR] [yii\base\ErrorException:1] yii\base\ErrorException: Maximum execution time of 30 seconds exceeded in /home/site/releases/41/vendor/composer/ClassLoader.php:429',
            '2026-12-09 13:56:22 [web.ERROR] [yii\base\ErrorException:1] yii\base\ErrorException: Maximum execution time of 30 seconds exceeded in /home/site/releases/42/vendor/composer/ClassLoader.php:429',
            '2026-12-09 13:57:00 [web.INFO] [application] Request handled in /home/site/releases/42/web/index.php:12',
            '[09-Dec-2026 13:55:22 Europe/Amsterdam] PHP Fatal error:  Uncaught TypeError: x() in /home/site/releases/42/modules/Foo.php on line 7',
            '2026-12-09 13:58:00 [web.ERROR] [yii\web\HttpException:404] yii\web\NotFoundHttpException: Template not found in /home/site/releases/42/vendor/craftcms/cms/src/web/Controller.php:12',
            '2026-12-09 13:59:00 [queue.ERROR] [craft\db\Connection::open] SQLSTATE[HY000] [2002] Connection refused',
        ]);

        self::assertSame([
            'TypeError @ releases/*/modules/Foo.php:7',
            'craft\db\Connection::open',
            'yii\base\ErrorException @ releases/*/vendor/composer/ClassLoader.php:429',
        ], extractErrorSignatures($log));
    }

    public function testServerErrorHttpExceptionsCount(): void
    {
        $log = implode("\n", [
            '2026-12-09 13:58:00 [web.ERROR] [yii\web\HttpException:500] yii\web\ServerErrorHttpException: boom in /h/releases/4/modules/A.php:9',
            '2026-12-09 13:58:01 [web.ERROR] [yii\web\HttpException:503] yii\web\ServiceUnavailableHttpException: down in /h/releases/4/modules/B.php:2',
            '2026-12-09 13:58:02 [web.ERROR] [yii\web\HttpException:403] yii\web\ForbiddenHttpException: no in /h/releases/4/modules/C.php:1',
        ]);

        self::assertSame([
            'yii\web\ServerErrorHttpException @ releases/*/modules/A.php:9',
            'yii\web\ServiceUnavailableHttpException @ releases/*/modules/B.php:2',
        ], extractErrorSignatures($log));
    }

    public function testHttpExceptionsWithoutAStatusCodeCountUnlessTheyAreRecognisably4xx(): void
    {
        $log = implode("\n", [
            '2026-12-09 13:58:00 [web.ERROR] [application] yii\web\BadGatewayHttpException: upstream in /h/releases/4/modules/A.php:9',
            '2026-12-09 13:58:01 [web.ERROR] [application] yii\web\HttpException: odd in /h/releases/4/modules/B.php:2',
            '2026-12-09 13:58:02 [web.ERROR] [application] yii\web\NotFoundHttpException: missing in /h/releases/4/modules/C.php:1',
            '2026-12-09 13:58:03 [web.ERROR] [application] yii\web\TooManyRequestsHttpException: slow down in /h/releases/4/modules/D.php:1',
        ]);

        self::assertSame([
            'yii\web\BadGatewayHttpException @ releases/*/modules/A.php:9',
            'yii\web\HttpException @ releases/*/modules/B.php:2',
        ], extractErrorSignatures($log));
    }

    public function testLogBaselineRecordsOffsetAndSignaturesButNoLogText(): void
    {
        $web = $this->dir . '/web.log';
        file_put_contents($web, "2026-12-09 13:59:00 [web.ERROR] [TypeError] TypeError: x for jan@example.com in /s/releases/4/a.php:3\n");
        $empty = $this->dir . '/phperrors.log';
        touch($empty);

        $baseline = logBaseline([$web, $empty, $this->dir . '/missing.log']);

        self::assertSame([
            $web => ['offset' => (int) filesize($web), 'signatures' => ['TypeError @ releases/*/a.php:3']],
            $empty => ['offset' => 0, 'signatures' => []],
        ], $baseline);
        self::assertStringNotContainsString('example.com', (string) json_encode($baseline));
    }

    /**
     * Run host-probe.php as the deploy does (display_errors off) and return only its stdout.
     */
    private function runProbe(string ...$arguments): string
    {
        $command = [PHP_BINARY, '-d', 'display_errors=0', __DIR__ . '/../src/host-probe.php', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $stdout;
    }

    /**
     * Run host-probe.php as the deploy does and return its stdout and stderr.
     *
     * @return array{0: string, 1: string}
     */
    private function runProbeWithStderr(string ...$arguments): array
    {
        $command = [PHP_BINARY, '-d', 'display_errors=0', __DIR__ . '/../src/host-probe.php', ...$arguments];
        $process = proc_open($command, [1 => ['file', $this->dir . '/stdout', 'w'], 2 => ['file', $this->dir . '/stderr', 'w']], $pipes);
        self::assertIsResource($process);
        proc_close($process);

        return [(string) file_get_contents($this->dir . '/stdout'), (string) file_get_contents($this->dir . '/stderr')];
    }

    private function craftDatabase(string $dsn, string $prefix): PDO
    {
        $pdo = new PDO($dsn);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE {$prefix}migrations (id INTEGER PRIMARY KEY, track TEXT, name TEXT)");
        $pdo->exec("INSERT INTO {$prefix}migrations (track, name) VALUES ('craft', 'm240101_000000_a'), ('craft', 'm241001_000000_x'), ('content', 'm261201_000000_c')");
        $pdo->exec("CREATE TABLE {$prefix}info (id INTEGER PRIMARY KEY, schemaVersion TEXT, version TEXT)");
        $pdo->exec("INSERT INTO {$prefix}info (schemaVersion, version) VALUES ('5.0.0.20', '5.5.1')");
        $pdo->exec("CREATE TABLE {$prefix}plugins (id INTEGER PRIMARY KEY, handle TEXT, schemaVersion TEXT)");
        $pdo->exec("INSERT INTO {$prefix}plugins (handle, schemaVersion) VALUES ('formie', '2.1.0')");
        $pdo->exec("CREATE TABLE {$prefix}projectconfig (path TEXT PRIMARY KEY, value TEXT)");
        $pdo->exec("INSERT INTO {$prefix}projectconfig (path, value) VALUES ('b', '2'), ('a', '1')");
        $pdo->exec("CREATE TABLE {$prefix}elements (id INTEGER PRIMARY KEY, dateUpdated TEXT)");
        $pdo->exec("INSERT INTO {$prefix}elements (id, dateUpdated) VALUES (10, '2026-12-08 09:00:00'), (11, '2026-12-09 10:00:00')");

        return $pdo;
    }
}
