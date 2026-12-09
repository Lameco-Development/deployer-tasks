<?php

namespace Deployer;

require_once __DIR__ . '/host-probe.php';

/**
 * Parse .env content into an associative array.
 *
 * @param string $envContent The raw content of the .env file.
 * @return array Associative array of environment variables.
 */
function fetchEnv(string $envContent): array
{
    $env = [];
    foreach (preg_split('/\r?\n/', $envContent) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
            continue;
        }

        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, strlen('export ')));
        }

        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }

        $key = trim(substr($line, 0, $pos));
        if ($key === '') {
            continue;
        }

        $value = trim(substr($line, $pos + 1));
        if ($value === '') {
            $env[$key] = '';
            continue;
        }

        $quote = $value[0];
        if (($quote === '"' || $quote === "'") && str_ends_with($value, $quote)) {
            $value = substr($value, 1, -1);
            if ($quote === '"') {
                $value = str_replace(
                    ['\\n', '\\r', '\\t', '\\\\', '\\"', '\\$'],
                    ["\n", "\r", "\t", '\\', '"', '$'],
                    $value
                );
            }
        } else {
            $value = preg_replace('/\s[;#].*$/', '', $value);
            $value = trim((string) $value);
        }

        $env[$key] = $value;
    }
    return $env;
}

/**
 * Extract database credentials from an environment array.
 * Supports DATABASE_URL (Symfony), CRAFT_DB_* (Craft CMS), and Laravel style.
 *
 * @param array $env Associative array of environment variables.
 * @return array Array with [user, password, database] or [null, null, null] if not found.
 */
function extractDbCredentials(array $env): array
{
    if (! empty($env['DATABASE_URL'])) {
        $url = (string) $env['DATABASE_URL'];
        $parts = parse_url($url);
        if (is_array($parts) && (! isset($parts['scheme']) || in_array($parts['scheme'], ['mysql', 'mariadb'], true))) {
            $user = isset($parts['user']) ? rawurldecode($parts['user']) : null;
            $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : null;
            $name = isset($parts['path']) ? ltrim($parts['path'], '/') : null;
            if ($name !== null && $name !== '') {
                $query = [];
                if (isset($parts['query'])) {
                    parse_str($parts['query'], $query);
                }
                if (isset($query['dbname']) && $query['dbname'] !== '') {
                    $name = $query['dbname'];
                }
                return [$user, $pass, $name];
            }
        }
    } elseif (! empty($env['CRAFT_DB_DATABASE'])) {
        return [
            $env['CRAFT_DB_USER'] ?? null,
            $env['CRAFT_DB_PASSWORD'] ?? null,
            $env['CRAFT_DB_DATABASE'],
        ];
    } elseif (! empty($env['DB_DATABASE'])) { // Fallback for Laravel style
        return [
            $env['DB_USER'] ?? ($env['DB_USERNAME'] ?? null),
            $env['DB_PASSWORD'] ?? null,
            $env['DB_DATABASE'],
        ];
    }
    return [null, null, null];
}

/**
 * Extract database host and port from an environment array.
 * Supports DATABASE_URL (Symfony), CRAFT_DB_* (Craft CMS), and Laravel style.
 *
 * @param array $env Associative array of environment variables.
 * @return array Array with [host, port] or [null, null] if not found.
 */
function extractDbHostPort(array $env): array
{
    if (! empty($env['DATABASE_URL'])) {
        $url = (string) $env['DATABASE_URL'];
        $parts = parse_url($url);
        if (is_array($parts) && (! isset($parts['scheme']) || in_array($parts['scheme'], ['mysql', 'mariadb'], true))) {
            $host = isset($parts['host']) ? rawurldecode($parts['host']) : null;
            $port = isset($parts['port']) ? (int) $parts['port'] : null;
            return [$host, $port];
        }
    } elseif (! empty($env['CRAFT_DB_DATABASE'])) {
        return [
            $env['CRAFT_DB_SERVER'] ?? null,
            isset($env['CRAFT_DB_PORT']) ? (int) $env['CRAFT_DB_PORT'] : null,
        ];
    } elseif (! empty($env['DB_DATABASE'])) {
        return [
            $env['DB_HOST'] ?? null,
            isset($env['DB_PORT']) ? (int) $env['DB_PORT'] : null,
        ];
    }
    return [null, null];
}

/**
 * Resolve the SSH identity file to use for a Deployer host.
 * Falls back to the first existing of ~/.ssh/id_ed25519, ~/.ssh/id_rsa.
 *
 * @param \Deployer\Host\Host $host The Deployer host.
 * @return string|null Absolute path to the identity file, or null if none found.
 */
function resolveSshIdentityFile(\Deployer\Host\Host $host): ?string
{
    $home = $_SERVER['HOME'] ?? getenv('HOME') ?: null;

    $configured = $host->getIdentityFile();
    if ($configured !== null && $configured !== '') {
        if ($home !== null && str_starts_with($configured, '~/')) {
            $configured = $home . substr($configured, 1);
        }
        if (file_exists($configured)) {
            return $configured;
        }
    }

    if ($home === null) {
        return null;
    }

    foreach (['id_ed25519', 'id_rsa'] as $name) {
        $path = $home . '/.ssh/' . $name;
        if (file_exists($path)) {
            return $path;
        }
    }

    return null;
}

/**
 * Determine if the given Node.js version supports Corepack.
 *
 * @param string $versionString Node.js version string (e.g. "v16.13.0").
 * @return bool True if Corepack is supported, false otherwise.
 */
function nodeSupportsCorepack(string $versionString): bool
{
    if (preg_match('/v(\d+)\.(\d+)\.(\d+)/', $versionString, $m)) {
        $major = (int) $m[1];
        $minor = (int) $m[2];
        // Corepack from 14.19+, 16.9+, or >16
        return ($major === 14 && $minor >= 19) ||
            ($major === 16 && $minor >= 9) ||
            ($major > 16);
    }
    return false;
}

/**
 * Check if the given Composer package is present in composer.json (require or require-dev).
 *
 * @param string $package Composer package name.
 * @return bool True if the package is required, false otherwise.
 */
function composerHasPackage(string $package): bool
{
    $composerJsonPath = 'composer.json';
    if (! file_exists($composerJsonPath)) {
        return false;
    }
    $composer = json_decode(file_get_contents($composerJsonPath), true, 512, JSON_THROW_ON_ERROR);
    $require = array_merge(
        $composer['require'] ?? [],
        $composer['require-dev'] ?? []
    );
    return array_key_exists($package, $require);
}

/**
 * Build an SSH command string from a Deployer Host object.
 *
 * @param \Deployer\Host\Host $host The Deployer host to build the SSH command for.
 * @return string The SSH command prefix (e.g. "ssh -p 22 -i key user@host").
 */
function buildSshCommand(\Deployer\Host\Host $host): string
{
    // Deployer 8 removed Host::connectionOptionsString()/connectionOptionsArray();
    // only connectionOptions(): array remains. Reproduce v7's exact formatting
    // (implode of escapeshellarg'd flags) from whichever accessor the engine exposes.
    $optionsArray = method_exists($host, 'connectionOptions')
        ? $host->connectionOptions()        // Deployer 8
        : $host->connectionOptionsArray();  // Deployer 7
    $options = implode(' ', array_map(escapeshellarg(...), $optionsArray));
    $connection = escapeshellarg($host->connectionString());

    return 'ssh' . ($options !== '' ? ' ' . $options : '') . ' ' . $connection;
}

/**
 * Wrap a shell command for execution on a sync endpoint.
 *
 * Every wrapped command is executed locally via runLocally(). A remote endpoint
 * is reached over SSH; the local endpoint (null host) runs the command directly.
 *
 * @param \Deployer\Host\Host|null $host The endpoint host, or null for local.
 * @param string $command The shell command to wrap.
 * @return string The command to pass to runLocally().
 */
function wrapEndpointCommand(?\Deployer\Host\Host $host, string $command): string
{
    if (! $host instanceof \Deployer\Host\Host) {
        return $command;
    }

    return buildSshCommand($host) . ' ' . escapeshellarg($command);
}

/**
 * Read database credentials for a sync endpoint.
 *
 * Remote endpoints are read from {{deploy_path}}/shared/.env over SSH; the local
 * endpoint (null host) is read from the project-root .env file.
 *
 * @param \Deployer\Host\Host|null $host The endpoint host, or null for local.
 * @return array{0: string|null, 1: string|null, 2: string|null} [user, password, name].
 */
function readEndpointDbCredentials(?\Deployer\Host\Host $host): array
{
    if (! $host instanceof \Deployer\Host\Host) {
        if (! file_exists('.env')) {
            return [null, null, null];
        }

        $env = fetchEnv((string) file_get_contents('.env'));

        return extractDbCredentials($env);
    }

    $credentials = [null, null, null];

    on($host, function () use (&$credentials): void {
        within('{{deploy_path}}/shared', function () use (&$credentials): void {
            $env = fetchEnv(run('cat .env'));
            $credentials = extractDbCredentials($env);
        });
    });

    return $credentials;
}

/**
 * Resolve the shared base path for a sync endpoint.
 *
 * This is the directory that holds the synced subdirectories: {{deploy_path}}/shared
 * for a remote endpoint, or the local project root for the local endpoint.
 *
 * @param \Deployer\Host\Host|null $host The endpoint host, or null for local.
 * @return string The absolute shared base path.
 */
function getEndpointSharedPath(?\Deployer\Host\Host $host): string
{
    if (! $host instanceof \Deployer\Host\Host) {
        return (string) getcwd();
    }

    $sharedPath = '';

    on($host, function () use (&$sharedPath): void {
        $sharedPath = run('echo {{deploy_path}}/shared');
    });

    return $sharedPath;
}

/**
 * Determine if a given host is a staging environment.
 *
 * @param \Deployer\Host\Host $host The host to inspect.
 * @return bool True if the host is a staging environment, false otherwise.
 */
function hostIsStaging(\Deployer\Host\Host $host): bool
{
    $hostAlias = (string) ($host->getAlias() ?? '');
    $hostName = (string) ($host->getHostname() ?? '');
    $stage = (string) ($host->getLabels()['stage'] ?? '');

    return $stage === 'staging' || str_contains($hostAlias, 'staging') || str_contains($hostName, 'staging');
}

/**
 * Run a command locally with no timeout, compatible with Deployer 7 and 8.
 *
 * Deployer 7's runLocally() accepts an options array as its 2nd positional
 * argument (['timeout' => null]); Deployer 8 removed that form (the 2nd/3rd
 * positionals are now ?string $cwd / ?int $timeout). Branch on the v8-only
 * Host::connectionOptions() to pick the correct call shape; 0 disables the
 * timeout identically to v7's null.
 *
 * @param string $command The command to run locally.
 * @return string The command output.
 */
function runLocallyWithoutTimeout(string $command): string
{
    if (method_exists(\Deployer\Host\Host::class, 'connectionOptions')) {
        return runLocally($command, null, 0);
    }

    return runLocally($command, [
        'timeout' => null,
    ]);
}

/**
 * Determine if the current host is a staging environment.
 *
 * @return bool True if the current host is a staging environment, false otherwise.
 */
function isStaging(): bool
{
    $selectedHost = currentHost();
    if (! $selectedHost) {
        return false;
    }

    return hostIsStaging($selectedHost);
}

/**
 * Generate a deterministic minute value for cron jobs in 5-minute increments.
 * Tracks used values to avoid overlaps within the same deployment.
 * Returns values like 0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55.
 * When all 12 slots are used, it cycles back to the beginning.
 *
 * @return int A minute value in 5-minute increments (0-55).
 */
function getCronMinute(): int
{
    static $usedSlots = [];
    static $nextSlot = null;

    // Initialize on first call
    if ($nextSlot === null) {
        // Use http_user as the seed since it's unique per project
        $seed = get('http_user', false) ?: get('deploy_path');

        // Generate a deterministic starting slot for this project
        $nextSlot = abs(crc32((string) $seed)) % 12;
    }

    // Find the next available slot
    $slot = $nextSlot;
    $attempts = 0;

    // If we've cycled through all 12 slots, reset
    if (count($usedSlots) >= 12) {
        $usedSlots = [];
    }

    // Find next unused slot (or wrap around if all used)
    while (in_array($slot, $usedSlots, true) && $attempts < 12) {
        $slot = ($slot + 1) % 12;
        $attempts++;
    }

    // Mark this slot as used
    $usedSlots[] = $slot;

    // Update next slot for next call
    $nextSlot = ($slot + 1) % 12;

    // Convert slot to minute (multiply by 5)
    return $slot * 5;
}

/**
 * Resolves the package manager a project uses from its package.json
 * `packageManager` pin, which corepack already reads to pick the exact version.
 *
 * Defaults to yarn so projects predating the pin keep deploying unchanged. An
 * unrecognised pin throws rather than falling back, because falling back to yarn
 * would install from a lockfile the project no longer maintains.
 */
function resolvePackageManager(): string
{
    $default = 'yarn';

    if (! file_exists('package.json')) {
        return $default;
    }

    $manifest = json_decode((string) file_get_contents('package.json'), true);
    if (! is_array($manifest) || ! isset($manifest['packageManager'])) {
        return $default;
    }

    $name = explode('@', (string) $manifest['packageManager'])[0];
    if (! in_array($name, ['yarn', 'pnpm', 'npm'], true)) {
        throw new \RuntimeException(
            'Unsupported packageManager pin "' . $name . '" in package.json — expected yarn, pnpm or npm.'
        );
    }

    return $name;
}

/**
 * Decide whether a local checkout may be deployed.
 *
 * With `update_code_strategy = local_archive` Deployer uploads `git archive <branch>` from the
 * machine that runs `dep`, and `lameco:build_assets` always builds from the local working tree.
 * A local branch that is behind or ahead of origin would therefore ship the wrong code, and
 * uncommitted changes would end up in the asset build.
 *
 * @param string $branch          The branch being deployed.
 * @param string $localSha        `git rev-parse HEAD`.
 * @param string $remoteSha       `git rev-parse origin/<branch>` after a fetch; empty when origin has no such branch.
 * @param string $statusPorcelain `git status --porcelain` output.
 * @return string|null A message explaining why the deploy must stop, or null when it may proceed.
 */
function localCheckoutProblem(string $branch, string $localSha, string $remoteSha, string $statusPorcelain): ?string
{
    if ($remoteSha === '') {
        return sprintf('Branch "%s" does not exist on origin. Push it before deploying.', $branch);
    }

    if ($localSha !== $remoteSha) {
        return sprintf(
            'Local %1$s (%2$s) differs from origin/%1$s (%3$s). Pull or push first, so the deploy ships what is on origin.',
            $branch,
            substr($localSha, 0, 7),
            substr($remoteSha, 0, 7),
        );
    }

    if (trim($statusPorcelain) !== '') {
        return 'The working tree has uncommitted changes. Commit or stash them first (git stash -u): lameco:build_assets builds from the local files.';
    }

    return null;
}

/**
 * Classify a plain directory at {{current_path}}, where Deployer expects its symlink.
 *
 * `lameco:deactivate` leaves a directory that holds only its placeholder page, and a hosting panel can recreate
 * an empty docroot (directories, no files) as soon as it disappears. Anything else is real content.
 *
 * @param string $files           Output of `find . -type f | head -n 2`, run inside {{current_path}}.
 * @param string $placeholderFile The placeholder page as find prints it, e.g. `./web/index.html`.
 * @param bool   $isPlaceholder   Whether that page holds the `lameco:deactivate` placeholder.
 * @return string `placeholder`, `empty` or `other`.
 */
function classifyCurrentDirectory(string $files, string $placeholderFile, bool $isPlaceholder): string
{
    $files = trim($files);

    if ($files === '') {
        return 'empty';
    }

    if ($files === $placeholderFile && $isPlaceholder) {
        return 'placeholder';
    }

    return 'other';
}

/**
 * Whether Deployer runs inside GitHub Actions, where the workflow checks out the exact commit itself.
 */
function runsInCi(): bool
{
    return getenv('GITHUB_ACTIONS') === 'true';
}

/**
 * Decide whether the deploy target may differ from the host branch.
 *
 * Deployer's --branch, --tag and --revision options change what `deploy:update_code` archives (the
 * `target`), but not the host branch that `lameco:verify_deploy_branch` compares with origin. Outside CI
 * a deploy must therefore ship exactly the host branch; `-o branch=<name>` sets both at once.
 *
 * @return string|null A message explaining why the deploy must stop, or null when it may proceed.
 */
function targetProblem(string $target, string $hostBranch): ?string
{
    if ($target === $hostBranch) {
        return null;
    }

    return sprintf(
        'This deploy would ship "%1$s" instead of the host branch "%2$s" (--branch, --tag or --revision). Use -o branch=%1$s to deploy another branch: it is then checked against origin like the host branch.',
        $target,
        $hostBranch,
    );
}

/**
 * Whether the project config still stores Formie uploads in the webroot.
 *
 * A text match is enough here: deployer-tasks has no YAML parser as a dependency, and the filesystem path is
 * written literally as `@webroot/formie-uploads` in project config. Only that literal string is recognised: a
 * path set through an environment variable, or a `@webroot` filesystem with `formie-uploads` as its subpath, is
 * not, and then the project loses the shared `web/formie-uploads` directory.
 *
 * @param string $projectConfigPath Path to the Craft project config, relative to the project root by default.
 */
function usesWebrootFormieUploads(string $projectConfigPath = 'config/project/project.yaml'): bool
{
    if (! is_file($projectConfigPath)) {
        return false;
    }

    $projectConfig = file_get_contents($projectConfigPath);

    return $projectConfig !== false && str_contains($projectConfig, '@webroot/formie-uploads');
}

/**
 * Whether the production hold stops this deploy.
 *
 * A hold freezes normal deploys after an unhealthy release, but the fixes that end the incident must still get
 * through: a security deploy (`-o lane=security`), the revert of the rejected release (`-o lane=revert`) and a
 * human-approved fix forward (`-o override_hold=1`). None of them clears the hold; a human does that.
 */
function holdBlocksDeploy(bool $holdExists, string $lane, bool $overrideHold): bool
{
    if (! $holdExists || $overrideHold) {
        return false;
    }

    return ! in_array($lane, ['security', 'revert'], true);
}

/**
 * Whether a deploy is a security boundary that `lameco:rollback` never crosses.
 *
 * Route S deploys (`-o lane=security`) always are. A route-W release that carries a new security fix is one too,
 * but it must still be stopped by the hold like any route-W deploy, so the workflow marks it separately with
 * `-o security_boundary=1` instead of changing its lane.
 */
function isSecurityBoundary(string $lane, string $securityBoundaryOption): bool
{
    return $lane === 'security' || in_array(strtolower($securityBoundaryOption), ['1', 'true', 'yes'], true);
}

/**
 * Tasks in the deploy that are not known to leave the database alone.
 *
 * Any such task may write (a hook that seeds data after deploy:publish, a Symfony `database:migrate`), and a
 * rollback after an unknown write could serve old code against data it does not understand.
 *
 * @param list<string> $taskNames Names of all tasks the deploy runs, hooks included.
 * @param list<string> $allowed   Names or fnmatch() patterns of tasks that only read or whose writes are measured.
 * @return list<string> The unknown task names, each once, in deploy order.
 */
function unknownDeployTasks(array $taskNames, array $allowed): array
{
    $unknown = [];
    foreach ($taskNames as $name) {
        foreach ($allowed as $pattern) {
            if ($name === $pattern || fnmatch($pattern, $name)) {
                continue 2;
            }
        }
        $unknown[$name] = true;
    }

    return array_keys($unknown);
}

/**
 * Parse the output of the host probe's DB state (one labelled, tab-separated row per line) into a comparable state.
 *
 * Craft's own schemaVersion is what Craft checks before serving older code ("does not support backtracking"), so
 * it is part of the state; `info.version` is not, because a patch update without migrations changes only that.
 * `content` is a watermark over all elements; dbStateDifferences() leaves it out (editors keep working during a
 * deploy), rollbackDecision() uses it for writes since publication.
 *
 * `identity` is a hash of the connection (driver, host, port, socket, database, schema, table prefix; never the
 * credentials): equal states of two different databases say nothing about each other.
 *
 * @return array{migrations: array<string, array{count: int, last: string}>, craft: string, plugins: array<string, string>, project_config: ?string, content: ?array{count: int, max_id: ?int, updated: ?string}, identity: ?string}|null
 *         Null when the output holds no Craft schemaVersion, so the state is unknown.
 */
function parseDbState(string $output): ?array
{
    if (dbProbeFailure($output) !== null) {
        return null;
    }

    $state = [
        'migrations' => [],
        'craft' => null,
        'plugins' => [],
        'project_config' => null,
        'content' => null,
        'identity' => null,
    ];

    // Only line breaks: the content line of an empty elements table ends in two empty columns (`content\t0\t\t`).
    foreach (preg_split('/\r?\n/', trim($output, "\r\n")) as $line) {
        $columns = explode("\t", $line);
        switch ($columns[0]) {
            case 'migration':
                if (count($columns) === 4) {
                    $state['migrations'][$columns[1]] = [
                        'count' => (int) $columns[2],
                        'last' => $columns[3],
                    ];
                }
                break;
            case 'craft':
                $state['craft'] = $columns[1] ?? null;
                break;
            case 'plugin':
                if (count($columns) === 3) {
                    $state['plugins'][$columns[1]] = $columns[2];
                }
                break;
            case 'identity':
                if (count($columns) === 2 && preg_match('/^[0-9a-f]{64}$/', $columns[1])) {
                    $state['identity'] = $columns[1];
                }
                break;
            case 'projectconfig':
                $state['project_config'] = ($columns[1] ?? 'NULL') === 'NULL' ? null : $columns[1];
                break;
            case 'content':
                if (count($columns) === 4) {
                    $state['content'] = [
                        'count' => (int) $columns[1],
                        'max_id' => $columns[2] === '' ? null : (int) $columns[2],
                        'updated' => $columns[3] === '' ? null : $columns[3],
                    ];
                }
                break;
        }
    }

    if ($state['craft'] === null || $state['craft'] === '') {
        return null;
    }

    ksort($state['migrations']);
    ksort($state['plugins']);

    return $state;
}

/**
 * The reason the host probe gave for not measuring the DB state, or null when it measured.
 */
function dbProbeFailure(string $output): ?string
{
    return preg_match('/^unmeasured\t(.*)$/m', $output, $match) ? trim($match[1]) : null;
}

/**
 * Describe how two DB states differ.
 *
 * @return list<string> One line per difference; empty when the states are equal.
 */
function dbStateDifferences(array $before, array $after): array
{
    $differences = [];

    // A missing identity (a measurement from before it was recorded) is a difference as well: without it, two
    // equal states may be of two different databases.
    if (! isset($before['identity'], $after['identity'])) {
        $differences[] = 'DB identity was not measured';
    } elseif ($before['identity'] !== $after['identity']) {
        $differences[] = 'the database connection changed (another database, schema or table prefix)';
    }

    $tracks = array_unique([...array_keys($before['migrations'] ?? []), ...array_keys($after['migrations'] ?? [])]);
    sort($tracks);
    foreach ($tracks as $track) {
        if (($before['migrations'][$track] ?? null) !== ($after['migrations'][$track] ?? null)) {
            $differences[] = 'migrations on track ' . $track . ' changed';
        }
    }

    if (($before['craft'] ?? null) !== ($after['craft'] ?? null)) {
        $differences[] = 'Craft schemaVersion changed';
    }

    $plugins = array_unique([...array_keys($before['plugins'] ?? []), ...array_keys($after['plugins'] ?? [])]);
    sort($plugins);
    foreach ($plugins as $plugin) {
        if (($before['plugins'][$plugin] ?? null) !== ($after['plugins'][$plugin] ?? null)) {
            $differences[] = 'schemaVersion of plugin ' . $plugin . ' changed';
        }
    }

    if (($before['project_config'] ?? null) !== ($after['project_config'] ?? null)) {
        $differences[] = 'project config changed';
    }

    return $differences;
}

/**
 * Fold journal events (one JSON object per line in .dep/journal) into one entry per deploy or rollback.
 *
 * Each deploy entry gets a write verdict: `yes` when the DB state differs after migrations and project config,
 * `unknown` when that could not be shown (state not measured, a task outside the allowlist ran, the deploy did not
 * finish, no publication event), and `none` only when all of that is shown. Unknown counts as a write for every decision.
 *
 * @param list<array<string, mixed>> $events
 * @return list<array<string, mixed>>
 */
function foldJournal(array $events): array
{
    $entries = [];
    $deployIndex = [];

    foreach ($events as $event) {
        $type = $event['event'] ?? null;
        $release = isset($event['release']) ? (string) $event['release'] : null;

        if ($type === 'deploy_started' && $release !== null) {
            $entry = $event;
            unset($entry['event']);
            $entry = [
                'type' => 'deploy',
                ...$entry,
                'db_after' => null,
                'published' => false,
                'healthy' => false,
                'status' => 'started',
            ];
            $entries[] = $entry;
            $deployIndex[$release] = count($entries) - 1;
            continue;
        }

        if ($type === 'rollback') {
            $entry = $event;
            unset($entry['event']);
            $entries[] = [
                'type' => 'rollback',
                ...$entry,
            ];
            continue;
        }

        if ($type === 'deploy_published' && $release !== null && ! isset($deployIndex[$release])) {
            // Published without a journaled start (`--start-from`, a failed snapshot, the journal switched on
            // halfway): nothing is known about what this deploy wrote.
            $entries[] = [
                'type' => 'deploy',
                'release' => $release,
                'previous_release' => null,
                'unbound' => true,
                'at' => $event['at'] ?? null,
                'db_before' => null,
                'db_after' => null,
                'published' => true,
                'healthy' => false,
                'status' => 'published',
            ];
            $deployIndex[$release] = count($entries) - 1;
            continue;
        }

        // A failure without a release happened before the snapshot (git, lock): that attempt wrote nothing, and
        // it must not mark the deploy that may be running next to it.
        if ($release === null || ! isset($deployIndex[$release])) {
            continue;
        }
        $index = $deployIndex[$release];

        match ($type) {
            'deploy_measured' => $entries[$index]['db_after'] = $event['db_after'] ?? null,
            'deploy_published' => $entries[$index]['published'] = true,
            'deploy_finished' => $entries[$index]['status'] = 'succeeded',
            'deploy_failed' => $entries[$index]['status'] = 'failed',
            'deploy_healthy' => $entries[$index]['healthy'] = true,
            default => null,
        };
        if ($type === 'deploy_published' && $entries[$index]['status'] === 'started') {
            $entries[$index]['status'] = 'published';
        }
    }

    foreach ($entries as $i => $entry) {
        if ($entry['type'] === 'deploy') {
            [$entries[$i]['write'], $entries[$i]['write_reasons']] = deployWriteVerdict($entry);
        }
    }

    return $entries;
}

/**
 * @return array{0: string, 1: list<string>}
 */
function deployWriteVerdict(array $entry): array
{
    $before = $entry['db_before'] ?? null;
    $after = $entry['db_after'] ?? null;

    if (is_array($before) && is_array($after)) {
        $differences = dbStateDifferences($before, $after);
        if ($differences !== []) {
            return ['yes', $differences];
        }
    }

    $reasons = [];
    if (! is_array($before)) {
        $reasons[] = 'DB state before migrations was not measured';
    }
    if (! is_array($after)) {
        $reasons[] = 'DB state after migrations was not measured';
    }
    if (! empty($entry['unknown_tasks'])) {
        $reasons[] = 'tasks outside the read-only allowlist ran: ' . implode(', ', $entry['unknown_tasks']);
    }
    if (($entry['status'] ?? null) !== 'succeeded') {
        $reasons[] = 'deploy did not finish (status ' . ($entry['status'] ?? 'unknown') . ')';
    }
    if (! empty($entry['unbound'])) {
        $reasons[] = 'release was published without a journal snapshot';
    } elseif (empty($entry['published'])) {
        $reasons[] = 'release was never journaled as published';
    }

    return [$reasons === [] ? 'none' : 'unknown', $reasons];
}

/**
 * Decide whether `lameco:rollback` may switch back, and to which release.
 *
 * Old code is only trusted on a database it is known to have run on: the database now must equal what the bad
 * deploy left behind, which must equal what it started on, which must equal what the target release left behind
 * when its own deploy finished. Every attempt in between must be write-free as well (a failed attempt may have
 * migrated before it stopped), and no content may have been written since publication. Anything unmeasured counts
 * as a difference.
 *
 * @param list<array<string, mixed>> $entries        Folded journal, oldest first.
 * @param string                     $activeRelease  Release {{current_path}} points at now.
 * @param string                     $rollbackFrom   Release the caller judged bad (`-o rollback_from=`).
 * @param list<string>               $releasesOnDisk Directories under releases/.
 * @param array|null                 $currentDb      DB state measured now; null when it could not be measured.
 * @param list<string>               $releasesLogged Release names from Deployer's .dep/releases_log, oldest first.
 * @return array{allowed: bool, reason: string, target: ?string}
 */
function rollbackDecision(
    array $entries,
    string $activeRelease,
    string $rollbackFrom,
    array $releasesOnDisk,
    ?array $currentDb,
    array $releasesLogged = [],
): array {
    $refuse = fn (string $reason): array => [
        'allowed' => false,
        'reason' => $reason,
        'target' => null,
    ];

    if ($rollbackFrom === '') {
        return $refuse('Pass the release that was judged bad: -o rollback_from=<release>.');
    }
    if ($activeRelease !== $rollbackFrom) {
        return $refuse(sprintf('Release %s is not active (active: %s); a newer deploy or rollback replaced it.', $rollbackFrom, $activeRelease ?: 'none'));
    }

    $badIndex = count($entries) - 1;
    $bad = $entries === [] ? null : $entries[$badIndex];
    if ($bad === null || $bad['type'] !== 'deploy' || (string) $bad['release'] !== $rollbackFrom) {
        return $refuse(sprintf('The last journal entry is not the deploy of release %s, so it is unknown what happened since.', $rollbackFrom));
    }

    if ($bad['write'] !== 'none') {
        return $refuse(sprintf(
            'Deploy of release %s had %s write work (%s); old code could not be trusted with this database.',
            $rollbackFrom,
            $bad['write'] === 'yes' ? 'database' : 'unknown',
            implode('; ', $bad['write_reasons']),
        ));
    }

    if ($currentDb === null) {
        return $refuse('The DB state cannot be measured now, so writes since publication cannot be ruled out.');
    }
    $sincePublication = dbStateDifferences($bad['db_after'], $currentDb);
    if ($sincePublication !== []) {
        return $refuse('The DB state changed since publication: ' . implode('; ', $sincePublication) . '.');
    }
    $contentThen = $bad['db_after']['content'] ?? null;
    $contentNow = $currentDb['content'] ?? null;
    if (! is_array($contentThen) || ! is_array($contentNow)) {
        return $refuse('The content watermark was not measured, so content written since publication cannot be ruled out.');
    }
    if ($contentThen !== $contentNow) {
        return $refuse('Elements (content) were written since publication, by editors or by the cron or queue of release ' . $rollbackFrom . '.');
    }

    $target = isset($bad['previous_release']) ? (string) $bad['previous_release'] : '';
    if ($target === '') {
        return $refuse('The journal names no previous release for release ' . $rollbackFrom . '.');
    }

    $targetIndex = null;
    foreach ($entries as $i => $entry) {
        if ($i < $badIndex && $entry['type'] === 'deploy' && (string) $entry['release'] === $target) {
            $targetIndex = $i;
        }
        if ($entry['type'] === 'rollback' && (string) ($entry['from'] ?? '') === $target) {
            return $refuse('Release ' . $target . ' was rolled back before, so it is not a healthy release.');
        }
    }
    // `succeeded` only says the deploy command ran to its end; it is the strongest health evidence on the host.
    if ($targetIndex === null || $entries[$targetIndex]['status'] !== 'succeeded') {
        return $refuse('Release ' . $target . ' has no finished deploy in the journal, so it is not known to be healthy.');
    }
    if (empty($entries[$targetIndex]['published']) || ! empty($entries[$targetIndex]['unbound'])) {
        return $refuse('Release ' . $target . ' was never journaled as published, so it is not known to have run.');
    }
    // The workflow records a passing health check per release with lameco:journal:healthy. Until it does, no
    // release is known to be healthy and every rollback is refused.
    if (empty($entries[$targetIndex]['healthy'])) {
        return $refuse('Release ' . $target . ' was never journaled as healthy (lameco:journal:healthy), so it is not known to be a healthy release.');
    }

    $targetDb = $entries[$targetIndex]['db_after'] ?? null;
    $badStart = $bad['db_before'] ?? null;
    if (! is_array($targetDb) || ! is_array($badStart)) {
        return $refuse('The DB state after the deploy of release ' . $target . ' or before the deploy of release ' . $rollbackFrom . ' was not measured.');
    }
    $inBetween = dbStateDifferences($targetDb, $badStart);
    if ($inBetween !== []) {
        return $refuse(sprintf(
            'The database changed after release %s went live and before release %s started (%s); release %s never ran on it.',
            $target,
            $rollbackFrom,
            implode('; ', $inBetween),
            $target,
        ));
    }

    for ($i = $targetIndex + 1; $i < $badIndex; $i++) {
        $entry = $entries[$i];
        if ($entry['type'] === 'deploy' && ($entry['write'] ?? 'unknown') !== 'none') {
            return $refuse(sprintf(
                'Deploy attempt of release %s, between %s and %s, had %s write work (%s).',
                $entry['release'],
                $target,
                $rollbackFrom,
                $entry['write'] === 'yes' ? 'database' : 'unknown',
                implode('; ', $entry['write_reasons'] ?? []),
            ));
        }
    }

    // A release created after the target that the journal has no attempt for came from a run it never saw (journal
    // off, snapshot failed, `--start-from`): that run may have migrated, also when it started after the bad release
    // and stopped before its switch.
    $journaled = [];
    foreach ($entries as $entry) {
        if ($entry['type'] === 'deploy') {
            $journaled[(string) $entry['release']] = true;
        }
    }
    foreach (array_unique([...$releasesOnDisk, ...$releasesLogged]) as $release) {
        $release = (string) $release;
        if (isset($journaled[$release]) || $release === $target || $release === $rollbackFrom) {
            continue;
        }
        $afterTarget = compareReleases($release, $target, $releasesLogged);
        if ($afterTarget === null) {
            return $refuse(sprintf('The journal has no attempt for release %s, and its order against release %s is unknown.', $release, $target));
        }
        if ($afterTarget > 0) {
            return $refuse(sprintf(
                'The journal has no deploy attempt for release %s, created after %s; it may have written to the database.',
                $release,
                $target,
            ));
        }
    }

    if (! in_array($target, $releasesOnDisk, true)) {
        return $refuse('releases/' . $target . ' no longer exists on the host.');
    }

    // Every journaled security deploy counts, finished or not: rolling back past it could remove a security fix.
    foreach ($entries as $i => $entry) {
        if ($i > $targetIndex && $entry['type'] === 'deploy' && ! empty($entry['security'])) {
            return $refuse(sprintf(
                'Release %s is older than security release %s; rolling back would remove a security fix.',
                $target,
                $entry['release'],
            ));
        }
    }

    return [
        'allowed' => true,
        'reason' => 'Rolling back from ' . $rollbackFrom . ' to ' . $target . '.',
        'target' => $target,
    ];
}

/**
 * Order of two releases: by their place in the releases log when there is one (a project's own release_name may
 * be numeric and still not ascend), by number only without a log. Null when they cannot be ordered, also when the
 * log exists but lacks one of them.
 *
 * @param list<string> $releasesLogged
 */
function compareReleases(string $a, string $b, array $releasesLogged): ?int
{
    if ($releasesLogged === []) {
        return ctype_digit($a) && ctype_digit($b) ? (int) $a <=> (int) $b : null;
    }
    $positionA = array_search($a, $releasesLogged, true);
    $positionB = array_search($b, $releasesLogged, true);

    return $positionA === false || $positionB === false ? null : $positionA <=> $positionB;
}

/**
 * A `-o name=value` option as a string; empty when it was not passed.
 */
function optionString(string $name): string
{
    return has($name) ? trim((string) get($name)) : '';
}

/**
 * Names of all tasks `dep deploy` runs on this project, hooks included, in order.
 *
 * @return list<string>
 */
function deployTaskNames(): array
{
    return array_map(
        fn (\Deployer\Task\Task $task): string => $task->getName(),
        Deployer::get()->scriptManager->getTasks('deploy'),
    );
}

/**
 * Append one event to {{deploy_path}}/.dep/journal.
 *
 * The line travels base64-encoded: run() would otherwise expand `{{...}}` in log signatures, and the shell would
 * interpret quotes in them. Appends and rotation share the journal mutex: the finished and failed events are
 * written after deploy:unlock, when the next deploy may already be rotating the journal.
 */
function appendJournal(array $event): void
{
    $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    run('mkdir -p {{deploy_path}}/.dep && { ' . mutexCommand(
        '{{deploy_path}}/.dep/journal.lock',
        'printf %s ' . escapeshellarg(base64_encode($line)) . ' | base64 -d >> {{deploy_path}}/.dep/journal',
    ) . '; }');
}

/**
 * Keep the journal at 1,000 to 2,000 events, under the journal mutex.
 */
function rotateJournal(): void
{
    run('mkdir -p {{deploy_path}}/.dep && { ' . mutexCommand(
        '{{deploy_path}}/.dep/journal.lock',
        'cd {{deploy_path}}/.dep && if [ -f journal ] && [ "$(wc -l < journal)" -gt 2000 ]; then tail -n 1000 journal > journal.tmp && mv journal.tmp journal; fi',
    ) . '; }');
}

/**
 * The folded journal of the current host, oldest entry first. Only the last 300 events are read: enough for every
 * rollback decision (it looks back to the previous release), and little to print with -v.
 *
 * @return list<array<string, mixed>>
 */
function readJournal(): array
{
    $events = [];
    foreach (preg_split('/\r?\n/', run('if [ -f {{deploy_path}}/.dep/journal ]; then tail -n 300 {{deploy_path}}/.dep/journal; fi')) as $line) {
        $event = json_decode($line, true);
        if (is_array($event)) {
            $events[] = $event;
        }
    }

    return foldJournal($events);
}

/**
 * Run host-probe.php on the host; the arguments are passed as shell words (callers quote them). Output is only
 * what the probe validated: never credentials or log lines.
 *
 * The script is stored under its own hash, so it is uploaded once per version instead of with every call (about
 * 20 KB of base64 in each command, printed with -v). The upload replaces older versions atomically.
 */
function runHostProbe(string $arguments): string
{
    $script = (string) file_get_contents(__DIR__ . '/host-probe.php');
    $name = 'lameco-host-probe-' . substr(hash('sha256', $script), 0, 16) . '.php';
    $path = '{{deploy_path}}/.dep/' . $name;

    if (! test('[ -f ' . $path . ' ]')) {
        run(
            'mkdir -p {{deploy_path}}/.dep && printf %s ' . escapeshellarg(base64_encode($script)) . ' | base64 -d > ' . $path . '.tmp.$$'
            . ' && mv ' . $path . '.tmp.$$ ' . $path
            . ' && find {{deploy_path}}/.dep -maxdepth 1 -name \'lameco-host-probe*.php\' ! -name ' . escapeshellarg($name) . ' -exec rm -f {} +',
        );
    }

    return run('{{bin/php}} -d display_errors=0 ' . $path . ' ' . $arguments . ' 2>/dev/null', timeout: 60);
}

/**
 * Measure migration history, schemaVersions, the project config hash and the content watermark from Craft's
 * tables, with the connection Craft itself would use for $releaseDir.
 *
 * The host probe reads the credentials and queries on the host; nothing secret passes through a command line, an
 * output or an exception message. Any failure yields null: an unmeasured state, which every decision treats as a
 * possible write. Only a fixed-text reason is printed.
 */
function measureDbState(string $releaseDir): ?array
{
    try {
        $output = runHostProbe('db-state ' . escapeshellarg($releaseDir));
    } catch (\Throwable $exception) {
        // The exception message holds the command and its output; neither is needed to say that it failed.
        rawWarning('DB state not measured: the host probe did not finish (' . new \ReflectionClass($exception)->getShortName() . ').');
        return null;
    }

    $state = parseDbState($output);
    if ($state === null) {
        rawWarning('DB state not measured: ' . (dbProbeFailure($output) ?? 'no Craft schemaVersion found') . '.');
    }

    return $state;
}

/**
 * Byte offset and error signatures of the newest log files, so the health check after the deploy can tell new
 * errors from known ones. The host probe reads the last 128 KiB of each file and returns signatures only.
 *
 * @return array<string, array{offset: int, signatures: list<string>}>
 */
function measureLogBaseline(): array
{
    $files = [];
    foreach (get('lameco_journal_log_files') as $pattern) {
        // Unquoted, so the shell expands the glob; the patterns come from configuration, not from input.
        $files[] = '$(ls -1t -- ' . $pattern . ' 2>/dev/null | head -n 2)';
    }
    $fpmLog = (string) get('lameco_php_fpm_error_log');
    if ($fpmLog !== '') {
        $files[] = escapeshellarg($fpmLog);
    }

    try {
        $baseline = json_decode(runHostProbe('log-baseline ' . implode(' ', $files)), true);
    } catch (\Throwable $exception) {
        rawWarning('Log baseline not recorded: the host probe did not finish (' . new \ReflectionClass($exception)->getShortName() . ').');
        return [];
    }

    return is_array($baseline) ? $baseline : [];
}

/**
 * A warning with free text in it (a hold reason, a decision): Deployer's warning() runs parse() on its message,
 * which throws on `{{...}}` and would expand configuration into it.
 */
function rawWarning(string $message): void
{
    output()->writeln(
        '<fg=yellow;options=bold>warning</> <comment>' . \Symfony\Component\Console\Formatter\OutputFormatter::escape($message) . '</comment>',
    );
}

/**
 * An info line with free text in it; see rawWarning().
 */
function rawInfo(string $message): void
{
    output()->writeln('<fg=green;options=bold>info</> ' . \Symfony\Component\Console\Formatter\OutputFormatter::escape($message));
}

// Health journal: one JSON event per line in {{deploy_path}}/.dep/journal, folded into one entry per deploy or
// rollback by foldJournal(). The deploy workflow reads the verdict with lameco:journal:last, and lameco:rollback
// decides from it. Writing the journal must never break a deploy: a missing event leaves the verdict "unknown".
function journalEvent(string $what, callable $event): void
{
    if (! get('lameco_health_journal')) {
        return;
    }

    try {
        appendJournal($event());
    } catch (\Throwable $exception) {
        // Not warning() and not the message: warning() parses `{{...}}` and would throw on it, and the message of a
        // failed run() holds the command and its output.
        rawWarning('Health journal: ' . $what . ' not recorded (' . failureSummary($exception) . ').');
    }
}

/**
 * What failed, without the exception message: the class, and the exit code of a failed command. A message can
 * hold a command's output, and with it whatever a project printed.
 */
function failureSummary(\Throwable $exception): string
{
    $summary = new \ReflectionClass($exception)->getShortName();
    if ($exception instanceof \Deployer\Exception\RunException) {
        $summary .= ', exit code ' . $exception->getExitCode();
    }

    return $summary;
}

function holdPath(): string
{
    return '{{deploy_path}}/shared/.dep/production-hold';
}

/**
 * The refusal message when the production hold stops this deploy, or null when it may go on.
 */
function holdRefusal(): ?string
{
    if (! test('[ -f ' . holdPath() . ' ]')) {
        return null;
    }

    $hold = json_decode(run('cat ' . holdPath()), true);
    $reason = is_array($hold) ? (string) ($hold['reason'] ?? '') : '';
    $lane = optionString('lane');
    $override = in_array(optionString('override_hold'), ['1', 'true'], true);

    if (! holdBlocksDeploy(true, $lane, $override)) {
        rawWarning('Production hold is set (' . $reason . '); this deploy passes because of ' . ($override ? 'override_hold' : 'lane=' . $lane) . '. The hold stays.');
        return null;
    }

    return 'Production hold is set: ' . $reason . "\n"
        . 'Only -o lane=security, -o lane=revert or an approved -o override_hold=1 deploy passes. A human clears the hold with lameco:hold:clear.';
}

/**
 * A shell command that runs $command while holding the mkdir mutex $lockDir (a shell word), and releases it when
 * the command ends, if it still owns it. Gives up with exit code 75 after 30 seconds; a mutex older than five
 * minutes is left over from a killed run and is taken over.
 */
function mutexCommand(string $lockDir, string $command): string
{
    return acquireMutexCommand($lockDir, bin2hex(random_bytes(8)))
        . 'trap \'if [ "$(cat "$l/owner" 2>/dev/null)" = "$t" ]; then rm -rf "$l"; fi\' EXIT; ' . $command;
}

/**
 * The first half of mutexCommand(): takes the mutex and leaves it taken, with `$l` set to its path and `$t` to
 * $token, which it writes to `$l/owner`.
 *
 * Taking over a stale mutex happens under a second mutex (`$l.takeover`), which re-checks the age before removing
 * it: two runs that both saw the same stale mutex would otherwise both remove it, the second one removing the
 * fresh mutex of the first. After the removal every run competes on mkdir again, so exactly one gets it. A takeover
 * guard older than five minutes is left by a run killed during its takeover and is removed.
 */
function acquireMutexCommand(string $lockDir, string $token): string
{
    $stale = '[ -n "$(find "$1" -maxdepth 0 -mmin +5 2>/dev/null)" ]';

    return 'l=' . $lockDir . '; t=' . escapeshellarg($token) . '; i=0; '
        . 'lameco_stale() { ' . $stale . '; }; '
        . 'while ! mkdir "$l" 2>/dev/null; do '
        . 'if lameco_stale "$l"; then '
        . 'if mkdir "$l.takeover" 2>/dev/null; then '
        . 'if lameco_stale "$l"; then rm -rf "$l"; fi; rmdir "$l.takeover"; continue; '
        . 'elif lameco_stale "$l.takeover"; then rmdir "$l.takeover" 2>/dev/null; fi; '
        . 'fi; '
        . 'i=$((i+1)); if [ "$i" -gt 30 ]; then echo "$l is held by another run." >&2; exit 75; fi; sleep 1; '
        . 'done; echo "$t" > "$l/owner"; ';
}

/**
 * The publication mutex: lameco:hold:set and lameco:hold:clear take it for their change, and a deploy holds it
 * from its last hold check until deploy:symlink is done, so a hold is either seen by that check or set after the
 * switch.
 */
function holdLockPath(): string
{
    return '{{deploy_path}}/shared/.dep/production-hold.lock';
}

/**
 * A shell command that runs $command (with `$d` set to shared/.dep) under the publication mutex.
 */
function holdMutation(string $command): string
{
    return 'd={{deploy_path}}/shared/.dep; mkdir -p "$d" && { ' . mutexCommand(holdLockPath(), $command) . '; }';
}

/**
 * Run a task with its before() and after() hooks, as `dep <task>` would; invoke() runs the task alone.
 */
function invokeWithHooks(string $taskName): void
{
    foreach (Deployer::get()->scriptManager->getTasks($taskName) as $task) {
        invoke($task->getName());
    }
}
