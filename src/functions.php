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
 * Whether a deploy is a security boundary that `lameco:rollback` never goes back past.
 *
 * Security deploys (`-o lane=security`) always are. A normal release that carries a security fix must still be
 * stopped by the hold, so the workflow marks it with `-o security_boundary=1` instead of changing its lane.
 */
function isSecurityBoundary(string $lane, string $securityBoundaryOption): bool
{
    return $lane === 'security' || in_array(strtolower($securityBoundaryOption), ['1', 'true', 'yes'], true);
}

/**
 * The deploy tasks whose output tells whether migrations were applied, per project type: the recipes' own
 * migration steps (and `craft:up`, which runs migrate/all and project-config/apply).
 *
 * @return list<string>
 */
function migrationTasks(string $projectType): array
{
    return match ($projectType) {
        'craftcms' => ['craft:migrate/all', 'craft:migrate/up', 'craft:up'],
        'symfony', 'kunstmaan' => ['database:migrate'],
        'laravel' => ['artisan:migrate'],
        default => [],
    };
}

/**
 * Project tasks whose name contains "migrat" but that are known to touch no database, so they leave a deploy's
 * migration result alone. `formie_uploads:migrate` moves Formie uploads on disk.
 */
const NON_DATABASE_MIGRATION_TASKS = ['formie_uploads:migrate'];

/**
 * The tasks among $taskNames that look like a migration step (their name contains "migrat") but whose result is
 * not captured: not one of the recipe's own steps, not lameco's capture tasks and not a known non-database task.
 * Each makes the deploy's migration result `unknown`, so a rollback across it is refused.
 *
 * @param list<string> $taskNames
 * @return list<string>
 */
function uncapturedMigrationTasks(array $taskNames, string $projectType): array
{
    return array_values(array_filter(
        $taskNames,
        fn (string $name): bool => stripos($name, 'migrat') !== false
            && ! str_starts_with($name, 'lameco:migrations:')
            && ! in_array($name, migrationTasks($projectType), true)
            && ! in_array($name, NON_DATABASE_MIGRATION_TASKS, true),
    ));
}

/**
 * Extended regular expressions for the output of a migration step: `yes` when migrations were applied, `no` when
 * there was nothing to apply. Taken from the frameworks' own messages: Craft's MigrateController (migrate/all,
 * migrate/up), Doctrine Migrations' MigrateCommand and DbalMigrator, Laravel's Migrator.
 *
 * @return array{yes: string, no: string}|null
 */
function migrationOutputPatterns(string $projectType): ?array
{
    return match ($projectType) {
        'craftcms' => [
            'yes' => '[0-9]+ migrations? (was|were) applied|Migrated up successfully',
            'no' => 'No new migrations found',
        ],
        'symfony', 'kunstmaan' => [
            'yes' => 'Successfully migrated',
            'no' => 'Already at the (latest|current) version|You are already at version|No migrations to execute|there are no registered migrations',
        ],
        'laravel' => [
            'yes' => 'Running migrations|Migrated:',
            'no' => 'Nothing to migrate',
        ],
        default => null,
    };
}

/**
 * Marker line the capture wrapper writes before each captured command's output.
 */
const MIGRATION_CAPTURE_MARKER = 'lameco-captured-command';

/**
 * `{{bin/php}}` for the duration of a migration step: runs $php with the same arguments, exit code and stdout, and
 * appends the stdout to $captureFile (mode 600). All three recipes run their migration command through
 * `{{bin/php}}` (`{{bin/console}}` and `{{bin/artisan}}` included), also when a project redefines the task, so this
 * reads the step's own output without changing the task. Null when $php is more than words of a command (shell
 * syntax would break inside the wrapper); the step's result then stays unknown.
 */
function migrationCaptureCommand(string $php, string $captureFile): ?string
{
    if (! preg_match('#^[A-Za-z0-9_./=:+-]+( [A-Za-z0-9_./=:+-]+)*$#', $php)) {
        return null;
    }

    $script = 'umask 077; f=$1; shift; o=$(env "$@"); s=$?; '
        . 'printf "%s\n%s\n" ' . MIGRATION_CAPTURE_MARKER . ' "$o" >> "$f"; printf "%s\n" "$o"; exit $s';

    return 'sh -c ' . escapeshellarg($script) . ' lameco-capture ' . escapeshellarg($captureFile) . ' ' . $php;
}

/**
 * A shell command that prints `yes`, `no` or `unknown` for the captured output of a migration step and removes the
 * capture. The output is judged on the host, so nothing a migration printed passes through Deployer twice.
 * Unknown: nothing was captured (the step did not run its command through `{{bin/php}}`), or the output matches
 * neither pattern.
 */
function migrationOutcomeCommand(string $projectType, string $captureFile): string
{
    $file = escapeshellarg($captureFile);
    $patterns = migrationOutputPatterns($projectType);
    if ($patterns === null) {
        return 'rm -f ' . $file . '; echo unknown';
    }

    return 'f=' . $file . '; '
        . 'if ! grep -qx ' . MIGRATION_CAPTURE_MARKER . ' "$f" 2>/dev/null; then echo unknown; '
        . 'elif grep -Eq ' . escapeshellarg($patterns['yes']) . ' "$f"; then echo yes; '
        . 'elif grep -Eq ' . escapeshellarg($patterns['no']) . ' "$f"; then echo no; '
        . 'else echo unknown; fi; rm -f "$f"';
}

/**
 * The migrations verdict of a deploy that ran several migration steps: `yes` beats `unknown` beats `no`.
 */
function combineMigrations(string $a, string $b): string
{
    foreach (['yes', 'unknown'] as $verdict) {
        if ($a === $verdict || $b === $verdict) {
            return $verdict;
        }
    }

    return $a === 'no' && $b === 'no' ? 'no' : 'unknown';
}

/**
 * Why `lameco:rollback` must not switch from $current to $target, or null when it may.
 *
 * A rollback puts old code on the database as it is now, so every deploy after the target (the one being rolled
 * back, and any later attempt that stopped before its switch) must be journaled without migrations; a missing
 * entry or an undetermined result counts as migrations. A security deploy after the target would be undone by
 * the switch, so it refuses as well.
 *
 * @param list<array<string, mixed>> $journal        Journal lines, oldest first.
 * @param list<string>               $releasesLogged Release names in the order of Deployer's .dep/releases_log.
 */
function rollbackRefusal(array $journal, array $releasesLogged, string $current, string $target): ?string
{
    $targetAt = array_search($target, $releasesLogged, true);
    $currentAt = array_search($current, $releasesLogged, true);
    if ($targetAt === false || $currentAt === false || $targetAt >= $currentAt) {
        return 'release ' . $target . ' is not a release older than the current release ' . $current . ' in .dep/releases_log.';
    }

    $deploys = [];
    foreach ($journal as $line) {
        if (($line['event'] ?? null) === 'deploy' && isset($line['release'])) {
            $deploys[(string) $line['release']] = $line;
        }
    }

    foreach (array_slice($releasesLogged, $targetAt + 1) as $release) {
        $deploy = $deploys[$release] ?? null;
        if ($deploy === null) {
            return 'the deploy of release ' . $release . ' is not in the journal, so it is unknown whether it applied database migrations.';
        }
        if (($deploy['security'] ?? false) === true) {
            return 'release ' . $release . ' is a security deploy; the target ' . $target . ' is older.';
        }
        $migrations = $deploy['migrations'] ?? 'unknown';
        if ($migrations === 'yes') {
            return 'the deploy of release ' . $release . ' applied database migrations.';
        }
        if ($migrations !== 'no') {
            return 'it is unknown whether the deploy of release ' . $release . ' applied database migrations.';
        }
    }

    return null;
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
 * Append one line to {{deploy_path}}/.dep/journal, under the journal mutex: a deploy writes its line after
 * deploy:unlock, when the next deploy or a rollback may be writing too.
 *
 * The line travels base64-encoded, so neither run() (`{{...}}`) nor the shell (quotes) interprets it.
 */
function appendJournal(array $line): void
{
    $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    run('mkdir -p {{deploy_path}}/.dep && { ' . mutexCommand(
        '{{deploy_path}}/.dep/journal.lock',
        'printf %s ' . escapeshellarg(base64_encode($json)) . ' | base64 -d >> {{deploy_path}}/.dep/journal',
    ) . '; }');
}

/**
 * The last 300 journal lines of the current host, oldest first; lines that are no JSON object are skipped.
 *
 * @return list<array<string, mixed>>
 */
function readJournal(): array
{
    $lines = [];
    foreach (preg_split('/\r?\n/', run('if [ -f {{deploy_path}}/.dep/journal ]; then tail -n 300 {{deploy_path}}/.dep/journal; fi')) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $lines[] = $decoded;
        }
    }

    return $lines;
}

/**
 * A warning with free text in it (a hold reason, a refusal): Deployer's warning() runs parse() on its message,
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

/**
 * What failed, without the exception message: the class, and the exit code of a failed command. A message holds
 * the command and its output, and with it whatever a project printed.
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
 * A shell command that runs $command while holding the mutex $lockFile (a shell word), and releases it when the
 * command ends, if it still owns it. Gives up with exit code 75 after 30 seconds; a mutex older than five minutes is
 * left over from a killed run and is taken over.
 */
function mutexCommand(string $lockFile, string $command): string
{
    return acquireMutexCommand($lockFile, bin2hex(random_bytes(8)))
        . 'trap \'' . releaseMutexCommand() . '\' EXIT; ' . $command;
}

/**
 * The first half of mutexCommand(): takes the mutex and leaves it taken, with `$l` set to its path and `$t` to
 * $token, which is the mutex file's content.
 *
 * The mutex is a file the shell creates with noclobber, an exclusive open the kernel decides, so exactly one run
 * creates it. Not `mkdir`: uutils coreutils' mkdir (Ubuntu 26.04) checks for the path before creating it, and two
 * runs can both succeed.
 *
 * Taking over a stale mutex happens under a second mutex (`$l.takeover`), which re-checks the age before removing
 * it: two runs that both saw the same stale mutex would otherwise both remove it, the second one removing the
 * fresh mutex of the first. After the removal every run competes on the create again, so exactly one gets it. A
 * takeover guard older than five minutes is left by a run killed during its takeover and is removed.
 */
function acquireMutexCommand(string $lockFile, string $token): string
{
    $stale = '[ -n "$(find "$1" -maxdepth 0 -mmin +5 2>/dev/null)" ]';

    return 'l=' . $lockFile . '; t=' . escapeshellarg($token) . '; i=0; '
        . 'lameco_stale() { ' . $stale . '; }; '
        . 'lameco_take() { (set -C; echo "$t" > "$1") 2>/dev/null; }; '
        . 'while ! lameco_take "$l"; do '
        . 'if lameco_stale "$l"; then '
        . 'if lameco_take "$l.takeover"; then '
        . 'if lameco_stale "$l"; then rm -f "$l"; fi; rm -f "$l.takeover"; continue; '
        . 'elif lameco_stale "$l.takeover"; then rm -f "$l.takeover"; fi; '
        . 'fi; '
        . 'i=$((i+1)); if [ "$i" -gt 30 ]; then echo "$l is held by another run." >&2; exit 75; fi; sleep 1; '
        . 'done; ';
}

/**
 * Removes the mutex `$l` if it still holds the token `$t`: after five minutes another run may have taken over a
 * mutex it considered stale. Contains no single quotes, so it fits in a trap.
 */
function releaseMutexCommand(): string
{
    return 'if [ "$(cat "$l" 2>/dev/null)" = "$t" ]; then rm -f "$l"; fi';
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
