<?php

namespace Deployer;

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
 * Parse the output of the DB state query (`mariadb -N -B`, one labelled row per line) into a comparable state.
 *
 * Craft's own schemaVersion is what Craft checks before serving older code ("does not support backtracking"), so
 * it is part of the state; `info.version` is not, because a patch update without migrations changes only that.
 *
 * @return array{migrations: array<string, array{count: int, last: string}>, craft: string, plugins: array<string, string>, project_config: ?string}|null
 *         Null when the output holds no Craft schemaVersion, so the state is unknown.
 */
function parseDbState(string $output): ?array
{
    $state = [
        'migrations' => [],
        'craft' => null,
        'plugins' => [],
        'project_config' => null,
    ];

    foreach (preg_split('/\r?\n/', trim($output)) as $line) {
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
            case 'projectconfig':
                $state['project_config'] = ($columns[1] ?? 'NULL') === 'NULL' ? null : $columns[1];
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
 * Describe how two DB states differ.
 *
 * @return list<string> One line per difference; empty when the states are equal.
 */
function dbStateDifferences(array $before, array $after): array
{
    $differences = [];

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
 * Error signatures in a log excerpt: exception class (or log category) plus file:line.
 *
 * Paths are made independent of the release directory, so the same error before and after a deploy has the same
 * signature. 4xx errors (`yii\web\HttpException` and its subclasses) are left out: a missing page is not a broken
 * release.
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
        if (str_contains($line, 'HttpException')) {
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

/**
 * Parse the log baseline command output: a `@@lameco-log <size> <path>` line per file, followed by its tail.
 *
 * @return array<string, array{offset: int, signatures: list<string>}>
 */
function parseLogBaseline(string $output): array
{
    $baseline = [];

    foreach (preg_split('/^@@lameco-log /m', $output, -1, PREG_SPLIT_NO_EMPTY) as $chunk) {
        [$header, $tail] = array_pad(explode("\n", $chunk, 2), 2, '');
        if (! preg_match('/^(\d+) (.+)$/', trim($header), $match)) {
            continue;
        }
        $baseline[$match[2]] = [
            'offset' => (int) $match[1],
            // Bounded, so one journal line stays far below the shell's argument size limit.
            'signatures' => array_slice(extractErrorSignatures($tail), 0, 200),
        ];
    }

    return $baseline;
}

/**
 * Fold journal events (one JSON object per line in .dep/journal) into one entry per deploy or rollback.
 *
 * Each deploy entry gets a write verdict: `yes` when the DB state differs after migrations and project config,
 * `unknown` when that could not be shown (state not measured, a task outside the allowlist ran, the deploy did not
 * finish), and `none` only when all of that is shown. Unknown counts as a write for every decision.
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

        if ($type === 'deploy_failed' && $release === null && $entries !== []) {
            // The failure hook cannot tell which release it belongs to: it is the deploy that is still running.
            $lastEntry = $entries[count($entries) - 1];
            if ($lastEntry['type'] === 'deploy' && in_array($lastEntry['status'], ['started', 'published'], true)) {
                $release = (string) $lastEntry['release'];
            }
        }

        if ($release === null || ! isset($deployIndex[$release])) {
            continue;
        }
        $index = $deployIndex[$release];

        match ($type) {
            'deploy_measured' => $entries[$index]['db_after'] = $event['db_after'] ?? null,
            'deploy_published' => $entries[$index]['published'] = true,
            'deploy_finished' => $entries[$index]['status'] = 'succeeded',
            'deploy_failed' => $entries[$index]['status'] = 'failed',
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

    return [$reasons === [] ? 'none' : 'unknown', $reasons];
}

/**
 * Decide whether `lameco:rollback` may switch back, and to which release.
 *
 * @param list<array<string, mixed>> $entries        Folded journal, oldest first.
 * @param string                     $activeRelease  Release {{current_path}} points at now.
 * @param string                     $rollbackFrom   Release the caller judged bad (`-o rollback_from=`).
 * @param list<string>               $releasesOnDisk Directories under releases/.
 * @param array|null                 $currentDb      DB state measured now; null when it could not be measured.
 * @return array{allowed: bool, reason: string, target: ?string}
 */
function rollbackDecision(array $entries, string $activeRelease, string $rollbackFrom, array $releasesOnDisk, ?array $currentDb): array
{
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

    $last = $entries === [] ? null : $entries[count($entries) - 1];
    if ($last === null || $last['type'] !== 'deploy' || (string) $last['release'] !== $rollbackFrom) {
        return $refuse(sprintf('The last journal entry is not the deploy of release %s, so it is unknown what happened since.', $rollbackFrom));
    }

    if ($last['write'] !== 'none') {
        return $refuse(sprintf(
            'Deploy of release %s had %s write work (%s); old code could not be trusted with this database.',
            $rollbackFrom,
            $last['write'] === 'yes' ? 'database' : 'unknown',
            implode('; ', $last['write_reasons']),
        ));
    }

    if ($currentDb === null) {
        return $refuse('The DB state cannot be measured now, so writes since publication cannot be ruled out.');
    }
    $sincePublication = dbStateDifferences($last['db_after'], $currentDb);
    if ($sincePublication !== []) {
        return $refuse('The DB state changed since publication: ' . implode('; ', $sincePublication) . '.');
    }

    $target = isset($last['previous_release']) ? (string) $last['previous_release'] : '';
    if ($target === '') {
        return $refuse('The journal names no previous release for release ' . $rollbackFrom . '.');
    }

    $targetIndex = null;
    foreach ($entries as $i => $entry) {
        if ($entry['type'] === 'deploy' && (string) $entry['release'] === $target) {
            $targetIndex = $i;
        }
        if ($entry['type'] === 'rollback' && (string) ($entry['from'] ?? '') === $target) {
            return $refuse('Release ' . $target . ' was rolled back before, so it is not a healthy release.');
        }
    }
    if ($targetIndex === null || $entries[$targetIndex]['status'] !== 'succeeded') {
        return $refuse('Release ' . $target . ' has no finished deploy in the journal, so it is not known to be healthy.');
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
 * interpret quotes in them.
 */
function appendJournal(array $event): void
{
    $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    run('mkdir -p {{deploy_path}}/.dep && printf %s ' . escapeshellarg(base64_encode($line)) . ' | base64 -d >> {{deploy_path}}/.dep/journal');
}

/**
 * The folded journal of the current host, oldest entry first.
 *
 * @return list<array<string, mixed>>
 */
function readJournal(): array
{
    $events = [];
    foreach (preg_split('/\r?\n/', run('if [ -f {{deploy_path}}/.dep/journal ]; then tail -n 1000 {{deploy_path}}/.dep/journal; fi')) as $line) {
        $event = json_decode($line, true);
        if (is_array($event)) {
            $events[] = $event;
        }
    }

    return foldJournal($events);
}

/**
 * Measure migration history, schemaVersions and the project config hash from Craft's tables.
 *
 * Read-only queries with the credentials of the shared .env. Any failure (no credentials, another database driver,
 * a missing table, no client) yields null: an unmeasured state, which every decision treats as a possible write.
 */
function measureDbState(): ?array
{
    try {
        $env = fetchEnv(run('cat {{deploy_path}}/shared/.env 2>/dev/null || true'));
        [$user, $password, $database] = extractDbCredentials($env);
        if (! isset($user, $password, $database) || ! in_array($env['CRAFT_DB_DRIVER'] ?? 'mysql', ['mysql', 'mariadb'], true)) {
            return null;
        }
        [$host, $port] = extractDbHostPort($env);

        $prefix = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($env['CRAFT_DB_TABLE_PREFIX'] ?? ''));
        $sql = implode(' ', [
            'SET SESSION group_concat_max_len = 4294967295;',
            "SELECT 'migration', track, COUNT(*), MAX(name) FROM `{$prefix}migrations` GROUP BY track ORDER BY track;",
            "SELECT 'craft', schemaVersion FROM `{$prefix}info`;",
            "SELECT 'plugin', handle, schemaVersion FROM `{$prefix}plugins` ORDER BY handle;",
            "SELECT 'projectconfig', MD5(GROUP_CONCAT(CONCAT(path, '=', value) ORDER BY path SEPARATOR '\\n')) FROM `{$prefix}projectconfig`;",
        ]);

        $command = 'MYSQL_PWD=' . escapeshellarg((string) $password) . ' mariadb -N -B'
            . ($host !== null ? ' -h ' . escapeshellarg((string) $host) : '')
            . ($port !== null ? ' -P ' . escapeshellarg((string) $port) : '')
            . ' -u ' . escapeshellarg((string) $user) . ' ' . escapeshellarg((string) $database)
            . ' -e ' . escapeshellarg($sql);

        return parseDbState(run($command));
    } catch (\Throwable $exception) {
        warning('DB state not measured: ' . $exception->getMessage());
        return null;
    }
}

/**
 * Byte offset and error signatures of the newest log files, so the health check after the deploy can tell new
 * errors from known ones. Only the last 128 KiB of each file is read.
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
        return parseLogBaseline(run(
            'for f in ' . implode(' ', $files) . '; do if [ -r "$f" ]; then '
            . 'printf \'@@lameco-log %s %s\n\' "$(wc -c < "$f" | tr -d \' \')" "$f"; tail -c 131072 "$f"; echo; fi; done',
        ));
    } catch (\Throwable $exception) {
        warning('Log baseline not recorded: ' . $exception->getMessage());
        return [];
    }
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
        warning('Health journal: ' . $what . ' not recorded: ' . $exception->getMessage());
    }
}

function holdPath(): string
{
    return '{{deploy_path}}/shared/.dep/production-hold';
}
