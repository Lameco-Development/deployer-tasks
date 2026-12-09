<?php

declare(strict_types=1);

/*
 * Runs on the deploy host, uploaded by runHostProbe() in functions.php:
 *
 *   php host-probe.php db-state <release dir>   Craft's DB state, one labelled line per value
 *   php host-probe.php log-baseline <file>...   size and error signatures per log file, as one JSON line
 *
 * It exists so that nothing secret or personal passes through Deployer: the DB credentials stay on the host (a
 * command or its output would be printed with -v, and a failing command's message lands in the CI log), and log
 * lines with request data never leave it, only their signatures. Its stdout carries only validated measurement
 * fields or fixed failure codes: whatever the release's autoloader or config/db.php prints is discarded.
 *
 * Written for PHP 7.4 and later, because it runs on the host's PHP, not on the PHP that runs Deployer.
 */

namespace Lameco\DeployerTasks\HostProbe;

use PDO;
use RuntimeException;
use Throwable;

/**
 * A reason the DB state cannot be measured. Its message is fixed text: never a driver or exception message,
 * which may contain credentials.
 */
final class ProbeFailure extends RuntimeException
{
}

/**
 * Parse a .env file the way phpdotenv reads Craft's: `KEY=value`, optional `export`, comments, single quotes
 * (literal), double quotes (escapes, `${VAR}`) and `${VAR}` in unquoted values.
 *
 * @return array<string, string>
 */
function parseDotenv(string $contents, array $processEnv = []): array
{
    $env = [];
    $lookup = function (array $match) use (&$env, $processEnv): string {
        $name = $match[1];
        if (array_key_exists($name, $processEnv)) {
            return (string) $processEnv[$name];
        }

        return $env[$name] ?? '';
    };

    foreach (preg_split('/\r?\n/', $contents) as $line) {
        if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/', $line, $match)) {
            continue;
        }
        $name = $match[1];
        $raw = $match[2];

        if ($raw !== '' && $raw[0] === "'") {
            $end = strpos($raw, "'", 1);
            $value = $end === false ? substr($raw, 1) : substr($raw, 1, $end - 1);
        } elseif ($raw !== '' && $raw[0] === '"') {
            preg_match('/^"((?:[^"\\\\]|\\\\.)*)"?/', $raw, $quoted);
            $value = strtr($quoted[1] ?? '', [
                '\\"' => '"',
                '\\\\' => '\\',
                '\\n' => "\n",
                '\\r' => "\r",
                '\\t' => "\t",
            ]);
            $value = preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', $lookup, $value);
        } else {
            $value = trim((string) preg_replace('/\s+#.*$/', '', $raw));
            $value = preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', $lookup, $value);
        }

        $env[$name] = $value;
    }

    return $env;
}

/**
 * The connection Craft would open, from config/db.php (if any) with the CRAFT_DB_* environment overrides on top,
 * normalised as craft\config\DbConfig does (url wins, then dsn, then the separate settings; empty driver is mysql;
 * the table prefix gets a trailing underscore).
 *
 * @param array<string, string> $env        Process environment plus the release's .env.
 * @param array<string, mixed>|null $fileConfig What config/db.php returned; null when there is none.
 * @return array{dsn: string, user: string, password: string, driver: string, prefix: string}
 */
function resolveDbConnection(array $env, ?array $fileConfig): array
{
    $settings = [
        'dsn' => 'DSN',
        'url' => 'URL',
        'driver' => 'DRIVER',
        'server' => 'SERVER',
        'port' => 'PORT',
        'unixSocket' => 'UNIX_SOCKET',
        'user' => 'USER',
        'password' => 'PASSWORD',
        'database' => 'DATABASE',
        'tablePrefix' => 'TABLE_PREFIX',
    ];

    $config = [];
    if ($fileConfig !== null) {
        // Craft 3 multi-environment config: '*' plus a key per CRAFT_ENVIRONMENT.
        if (array_key_exists('*', $fileConfig)) {
            $environment = $env['CRAFT_ENVIRONMENT'] ?? '';
            $config = array_merge(
                (array) $fileConfig['*'],
                $environment !== '' && isset($fileConfig[$environment]) ? (array) $fileConfig[$environment] : [],
            );
        } else {
            $config = $fileConfig;
        }
    }

    $prefix = 'CRAFT_DB_';
    if ($fileConfig === null) {
        $craftVariables = array_filter(array_keys($env), function (string $name): bool {
            return strpos($name, 'CRAFT_DB_') === 0;
        });
        // Craft 3 projects read DB_* in their config/db.php; without that file, fall back to the same names.
        if ($craftVariables === []) {
            $prefix = 'DB_';
        }
    }
    foreach ($settings as $setting => $suffix) {
        if (array_key_exists($prefix . $suffix, $env)) {
            $config[$setting] = $env[$prefix . $suffix];
        }
    }

    $url = (string) ($config['url'] ?? '');
    if ($url !== '') {
        $config = array_merge($config, urlToConfig($url));
    }

    $dsn = (string) ($config['dsn'] ?? '');
    if ($dsn !== '') {
        $colon = strpos($dsn, ':');
        $driver = $colon === false ? '' : strtolower(substr($dsn, 0, $colon));
    } else {
        $driver = strtolower((string) ($config['driver'] ?? ''));
        if ($driver === '') {
            $driver = 'mysql';
        }
        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new ProbeFailure('unsupported DB driver');
        }
        $database = (string) ($config['database'] ?? '');
        if ($database === '') {
            throw new ProbeFailure('no database configured');
        }
        $socket = (string) ($config['unixSocket'] ?? '');
        if ($driver === 'mysql' && $socket !== '') {
            $dsn = 'mysql:unix_socket=' . strtolower($socket) . ';dbname=' . $database;
        } else {
            $port = (string) ($config['port'] ?? '');
            if ($port === '' || $port === '0') {
                $port = $driver === 'mysql' ? '3306' : '5432';
            }
            $dsn = $driver . ':host=' . strtolower((string) ($config['server'] ?? '')) . ';dbname=' . $database . ';port=' . $port;
        }
    }
    if (! in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
        throw new ProbeFailure('unsupported DB driver');
    }

    $tablePrefix = (string) ($config['tablePrefix'] ?? '');
    if ($tablePrefix !== '' && substr($tablePrefix, -1) !== '_') {
        $tablePrefix .= '_';
    }
    if (! preg_match('/^[A-Za-z0-9_]*$/', $tablePrefix)) {
        throw new ProbeFailure('unsupported table prefix');
    }

    return [
        'dsn' => $dsn,
        'user' => (string) ($config['user'] ?? ''),
        'password' => (string) ($config['password'] ?? ''),
        'driver' => $driver,
        'prefix' => $tablePrefix,
    ];
}

/**
 * craft\helpers\Db::url2config(), for CRAFT_DB_URL.
 *
 * @return array<string, string>
 */
function urlToConfig(string $url): array
{
    $parsed = parse_url($url);
    if (! is_array($parsed) || ! isset($parsed['scheme'])) {
        throw new ProbeFailure('invalid DB URL');
    }

    $driver = in_array(strtolower($parsed['scheme']), ['pgsql', 'postgres', 'postgresql'], true) ? 'pgsql' : 'mysql';
    $config = [
        'driver' => $driver,
    ];
    if (isset($parsed['user'])) {
        $config['user'] = rawurldecode($parsed['user']);
    }
    if (isset($parsed['pass'])) {
        $config['password'] = rawurldecode($parsed['pass']);
    }

    $dsnParams = [];
    foreach ([
        'host' => ['server', 'host'],
        'port' => ['port', 'port'],
        'path' => ['database', 'dbname'],
    ] as $part => [$setting, $param]) {
        if (isset($parsed[$part])) {
            $value = trim((string) $parsed[$part], '/');
            $config[$setting] = $value;
            $dsnParams[] = $param . '=' . $value;
        }
    }
    $config['dsn'] = $driver . ':' . implode(';', $dsnParams) . (isset($parsed['query']) ? ';' . $parsed['query'] : '');

    return $config;
}

/**
 * Read-only queries on Craft's own tables. Any failing query fails the whole measurement: a partial state could
 * compare equal while the missing part changed.
 *
 * @return list<string>
 */
function dbStateLines(PDO $pdo, string $driver, string $prefix): array
{
    $q = function (string $name) use ($driver): string {
        return $driver === 'mysql' ? '`' . $name . '`' : '"' . $name . '"';
    };
    $table = function (string $name) use ($q, $prefix): string {
        return $q($prefix . $name);
    };

    $lines = [];
    // Values are printed as tab-separated fields; anything that could break a line or is not plain ASCII is not
    // passed on, so no table can smuggle text into the deploy log.
    $field = function ($value): string {
        $value = (string) $value;
        if (! preg_match('/^[\x20-\x7E]{0,255}$/', $value)) {
            throw new ProbeFailure('unexpected value in Craft tables');
        }

        return $value;
    };
    foreach ($pdo->query('SELECT ' . $q('track') . ', COUNT(*), MAX(' . $q('name') . ') FROM ' . $table('migrations')
        . ' GROUP BY ' . $q('track') . ' ORDER BY ' . $q('track'))->fetchAll(PDO::FETCH_NUM) as $row) {
        $lines[] = "migration\t" . $field($row[0]) . "\t" . (int) $row[1] . "\t" . $field($row[2]);
    }

    $schemaVersion = $pdo->query('SELECT ' . $q('schemaVersion') . ' FROM ' . $table('info'))->fetchColumn();
    $lines[] = "craft\t" . ($schemaVersion === false ? '' : $field($schemaVersion));

    foreach ($pdo->query('SELECT ' . $q('handle') . ', ' . $q('schemaVersion') . ' FROM ' . $table('plugins')
        . ' ORDER BY ' . $q('handle'))->fetchAll(PDO::FETCH_NUM) as $row) {
        $lines[] = "plugin\t" . $field($row[0]) . "\t" . $field($row[1]);
    }

    // Hashed here, row by row: MariaDB's GROUP_CONCAT silently truncates at max_allowed_packet, which would make
    // two different configs look equal.
    $hash = hash_init('sha256');
    $rows = $pdo->query('SELECT ' . $q('path') . ', ' . $q('value') . ' FROM ' . $table('projectconfig') . ' ORDER BY ' . $q('path'));
    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($hash, $row[0] . '=' . $row[1] . "\n");
    }
    $lines[] = "projectconfig\t" . hash_final($hash);

    // Every entry, asset, user, Formie submission or Commerce order is an element: a watermark over elements shows
    // content written after publication, by editors or by the release's own web, cron or queue code.
    $content = $pdo->query('SELECT COUNT(*), MAX(' . $q('id') . '), MAX(' . $q('dateUpdated') . ') FROM ' . $table('elements'))->fetch(PDO::FETCH_NUM);
    $lines[] = "content\t" . (int) $content[0] . "\t" . ($content[1] === null ? '' : (int) $content[1]) . "\t" . $field($content[2]);

    return $lines;
}

/**
 * The DB state of the Craft project in $releaseDir, as dbStateLines() or one `unmeasured<TAB>reason` line.
 * Never throws and never prints a credential or a driver message.
 *
 * @param array<string, string> $processEnv
 */
function dbState(string $releaseDir, array $processEnv): string
{
    try {
        $envFile = $releaseDir . '/.env';
        $dotenv = is_readable($envFile) ? parseDotenv((string) file_get_contents($envFile), $processEnv) : [];
        // Like Craft's createUnsafeImmutable(): a variable already set in the process wins over .env.
        $env = array_merge($dotenv, $processEnv);

        $fileConfig = null;
        if (is_file($releaseDir . '/config/db.php')) {
            $fileConfig = loadDbConfigFile($releaseDir, $dotenv);
        }

        $connection = resolveDbConnection($env, $fileConfig);
        try {
            $pdo = new PDO($connection['dsn'], $connection['user'], $connection['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (Throwable $exception) {
            throw new ProbeFailure('connection failed (code ' . preg_replace('/[^A-Za-z0-9]/', '', (string) $exception->getCode()) . ')');
        }

        limitStatements($pdo, $connection['driver']);
        try {
            return implode("\n", dbStateLines($pdo, $connection['driver'], $connection['prefix'])) . "\n";
        } catch (ProbeFailure $failure) {
            throw $failure;
        } catch (Throwable $exception) {
            throw new ProbeFailure('query failed (code ' . preg_replace('/[^A-Za-z0-9]/', '', (string) $exception->getCode()) . ')');
        }
    } catch (ProbeFailure $failure) {
        return "unmeasured\t" . $failure->getMessage() . "\n";
    } catch (Throwable $exception) {
        return "unmeasured\tunexpected " . preg_replace('/[^A-Za-z0-9_]/', '', (new \ReflectionClass($exception))->getShortName()) . "\n";
    }
}

/**
 * Evaluate config/db.php the way Craft does: with the release's autoloader (for craft\helpers\App::env()) and the
 * release's .env in the environment.
 *
 * @param array<string, string> $dotenv
 * @return array<string, mixed>
 */
function loadDbConfigFile(string $releaseDir, array $dotenv): array
{
    foreach ($dotenv as $name => $value) {
        if (getenv($name) === false) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    // Both files are project code: what they print (a debug echo of the password, a notice) is discarded here,
    // and main() discards anything printed later, by their shutdown functions or destructors.
    $level = ob_get_level();
    ob_start();
    try {
        if (is_file($releaseDir . '/vendor/autoload.php')) {
            require_once $releaseDir . '/vendor/autoload.php';
        }
        $config = (static function (string $file) {
            return require $file;
        })($releaseDir . '/config/db.php');
    } catch (Throwable $exception) {
        throw new ProbeFailure('config/db.php could not be evaluated');
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    if (is_object($config) && ! is_callable($config)) {
        $config = get_object_vars($config);
    }
    if (! is_array($config)) {
        throw new ProbeFailure('config/db.php returns no array');
    }

    return $config;
}

/**
 * Bound every query, so a slow or locked database delays a deploy by seconds, not by the run timeout.
 * Each statement is optional: MySQL, MariaDB and PostgreSQL each know only their own.
 */
function limitStatements(PDO $pdo, string $driver): void
{
    $statements = [
        'mysql' => ['SET SESSION MAX_EXECUTION_TIME = 10000', 'SET SESSION max_statement_time = 10', 'START TRANSACTION READ ONLY'],
        'pgsql' => ['SET statement_timeout = 10000', 'BEGIN READ ONLY'],
    ];
    foreach ($statements[$driver] ?? [] as $statement) {
        try {
            $pdo->exec($statement);
        } catch (Throwable $exception) {
            // Not supported by this server; the PDO timeout and the run timeout still bound the probe.
        }
    }
}

/**
 * Error signatures in a log excerpt: exception class (or log category) plus file:line.
 *
 * Paths are made independent of the release directory, so the same error before and after a deploy has the same
 * signature. 4xx errors (`yii\web\HttpException` with a 4xx code, or a recognisable 4xx class without one) are left
 * out: a missing page is not a broken release. Every other HTTP exception counts.
 *
 * @return list<string> Sorted, unique signatures.
 */
function extractErrorSignatures(string $log): array
{
    $signatures = [];

    foreach (preg_split('/\r?\n/', $log) as $line) {
        if (! preg_match('/\.(?:ERROR|CRITICAL|ALERT|EMERGENCY)\]|\[error\]|PHP (?:Fatal|Parse) error/', $line)) {
            continue;
        }
        if (isClientError($line)) {
            continue;
        }

        if (preg_match('/\] ([A-Za-z_][\w\\\\]*(?:Exception|Error)): /', $line, $match)
            || preg_match('/Uncaught ([A-Za-z_][\w\\\\]*)/', $line, $match)
            || preg_match('/^\S+ \S+ \[[^\]]+\] \[([^\]]+?)(?::\d+)?\]/', $line, $match)
        ) {
            $class = $match[1];
        } elseif (preg_match('/PHP (?:Fatal|Parse) error/', $line, $match)) {
            $class = $match[0];
        } else {
            $class = 'error';
        }

        $location = null;
        if (preg_match('# in (/\S+\.php):(\d+)#', $line, $match) || preg_match('# in (/\S+\.php) on line (\d+)#', $line, $match)) {
            $path = preg_replace('#^.*/releases/[^/]+/#', 'releases/*/', $match[1]);
            $location = $path . ':' . $match[2];
        }

        $signatures[$location === null ? $class : $class . ' @ ' . $location] = true;
    }

    $signatures = array_keys($signatures);
    sort($signatures, SORT_STRING);

    return $signatures;
}

function isClientError(string $line): bool
{
    if (strpos($line, 'HttpException') === false) {
        return false;
    }
    if (preg_match('/HttpException:(\d{3})\b/', $line, $match)) {
        return $match[1][0] === '4';
    }

    // No status code in the line: only the recognisable 4xx classes are left out; any other HttpException
    // (BadGatewayHttpException, a project's own subclass, a bare HttpException) counts as an error.
    return (bool) preg_match(
        '/\b(?:BadRequest|Unauthorized|Forbidden|NotFound|MethodNotAllowed|NotAcceptable|Conflict|Gone|UnsupportedMediaType'
        . '|RangeNotSatisfiable|UnprocessableEntity|TooManyRequests)HttpException\b/',
        $line,
    );
}

/**
 * Size and error signatures of each readable log file. Only the last 128 KiB is read; no log text is returned.
 *
 * @param list<string> $files
 * @return array<string, array{offset: int, signatures: list<string>}>
 */
function logBaseline(array $files): array
{
    $baseline = [];
    foreach ($files as $file) {
        if ($file === '' || ! is_file($file) || ! is_readable($file)) {
            continue;
        }
        $size = (int) filesize($file);
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            continue;
        }
        fseek($handle, max(0, $size - 131072));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        $baseline[$file] = [
            'offset' => $size,
            // Bounded, so one journal line stays far below the shell's argument size limit.
            'signatures' => array_slice(extractErrorSignatures($tail), 0, 200),
        ];
    }

    return $baseline;
}

/**
 * @param list<string> $argv
 */
/**
 * Writes its result straight to STDOUT: the output buffer opened below swallows everything else, so that is the
 * only thing that reaches Deployer.
 */
function main(array $argv): int
{
    $mode = $argv[1] ?? '';
    if ($mode === 'db-state') {
        fwrite(STDOUT, dbState((string) ($argv[2] ?? ''), getenv()));
        return 0;
    }
    if ($mode === 'log-baseline') {
        try {
            $baseline = logBaseline(array_slice($argv, 2));
        } catch (Throwable $exception) {
            $baseline = [];
        }
        fwrite(STDOUT, json_encode($baseline, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        return 0;
    }
    fwrite(STDERR, "Usage: host-probe.php db-state <release dir> | log-baseline <file>...\n");

    return 64;
}

// Only when run as a script on the host; functions.php and the tests load this file for its functions.
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__) {
    ini_set('display_errors', '0');
    // Discards all printed output until the process ends, shutdown functions and destructors of project code
    // included. Not removable, so project code that calls ob_end_flush() or ob_get_clean() cannot unwrap it.
    ob_start(
        static function (): string {
            return '';
        },
        0,
        PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE,
    );
    exit(main($_SERVER['argv']));
}
