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
 * The Node.js version in the contents of an `.nvmrc`: its first line that is not empty and not a comment.
 *
 * nvm allows comment lines (`# ...`); the whole file would not be a version `nvm use` accepts.
 *
 * @param string $contents Contents of `.nvmrc`.
 * @return string The version, or '' when the file holds none.
 */
function nvmrcVersion(string $contents): string
{
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && ! str_starts_with($line, '#')) {
            return $line;
        }
    }

    return '';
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
 * A `-o name=value` option as a string; empty when it was not passed.
 */
function optionString(string $name): string
{
    return has($name) ? trim((string) get($name)) : '';
}

/**
 * A `-o name=value` option exactly as typed (the last one wins); empty when it was not passed.
 *
 * For free text (a hold reason): get() runs parse() on it, which throws on `{{...}}` or expands configuration into
 * it, and Deployer's own option handling cuts a value at its second `=` and turns `1` or `true` into a bool.
 */
function rawOption(string $name): string
{
    $value = '';
    foreach ((array) input()->getOption('option') as $option) {
        $parts = explode('=', (string) $option, 2);
        if (trim($parts[0]) === $name) {
            $value = trim($parts[1] ?? '');
        }
    }

    return $value;
}

/**
 * Seconds a journal command or the read of the hold reason may take: neither is worth stalling a deploy for: without this, a journal path
 * that blocks (a FIFO, a hung mount) holds the deploy for Deployer's default 300 seconds per command.
 */
const SIDE_IO_TIMEOUT = 15;

/**
 * Append one line to {{deploy_path}}/.dep/journal; false when that path exists but is no regular file (then nothing
 * is written: appending to a FIFO or a device would block or go nowhere).
 *
 * The line travels base64-encoded, so neither run() (`{{...}}`) nor the shell (quotes) interprets it. A deploy
 * writes its line after deploy:unlock, when the next deploy may be writing too; the line is far below the page size
 * and base64 writes it with one write() to a file opened for appending, so two lines do not interleave.
 */
function appendJournal(array $line): bool
{
    $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";

    return run(
        'mkdir -p {{deploy_path}}/.dep && j={{deploy_path}}/.dep/journal'
        . ' && if [ -e "$j" ] && ! [ -f "$j" ]; then echo not-regular;'
        . ' else printf %s ' . escapeshellarg(base64_encode($json)) . ' | base64 -d >> "$j"; fi',
        timeout: SIDE_IO_TIMEOUT,
    ) !== 'not-regular';
}

/**
 * The last journal line of the current host, or null when there is none; a line that is no JSON object counts as
 * none.
 *
 * @return array<string, mixed>|null
 */
function lastJournalLine(): ?array
{
    $line = json_decode(run('if [ -f {{deploy_path}}/.dep/journal ]; then tail -n 1 {{deploy_path}}/.dep/journal; fi', timeout: SIDE_IO_TIMEOUT), true);

    return is_array($line) ? $line : null;
}

/**
 * A warning with free text in it (a hold reason): Deployer's warning() runs parse() on its message, which throws on
 * `{{...}}` and would expand configuration into it.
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
 * The refusal message when the production hold stops this deploy, or null when it may go on. Without a hold file it
 * only runs one `test`, so a deploy without a hold cannot fail here on anything but the connection itself.
 *
 * The hold is the existence of the path; its content is only the reason shown. A reason that cannot be read (no
 * regular file, no permission, a read that hangs, no JSON) is shown as empty: it neither lifts the hold nor stops
 * the deploys that pass it.
 */
function holdRefusal(): ?string
{
    if (! test('[ -e ' . holdPath() . ' ]')) {
        return null;
    }

    try {
        $hold = json_decode(run('if [ -f ' . holdPath() . ' ]; then cat ' . holdPath() . ' 2>/dev/null; fi; true', timeout: SIDE_IO_TIMEOUT), true);
    } catch (\Throwable) {
        $hold = null;
    }
    $reason = is_array($hold) && is_scalar($hold['reason'] ?? null) ? (string) $hold['reason'] : '';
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
 * The Craft caches that hold asset names of a release, as a command per name, in the order they must run: Blitz stores
 * pages made from the data cache. Their output goes nowhere: -v and --log would show it.
 *
 * @return array<string, \Closure(): void>
 */
function craftCacheSteps(): array
{
    return [
        'craft clear-caches/data' => function (): void {
            run('{{bin/php}} {{current_path}}/craft clear-caches/data --interactive=0 >/dev/null 2>&1');
        },
        'craft blitz/cache/clear' => function (): void {
            if (test('[ -d {{current_path}}/vendor/putyourlightson/craft-blitz ]')) {
                run('{{bin/php}} {{current_path}}/craft blitz/cache/clear --interactive=0 >/dev/null 2>&1');
            }
        },
    ];
}

/**
 * Run a task with its before() and after() hooks on the current host, as `dep <task>` would: invoke() runs the task
 * alone, and it ignores a task's `->disable()` and host selection (`->select()`), which Deployer's own planning
 * applies.
 */
function invokeWithHooks(string $taskName): void
{
    foreach (Deployer::get()->scriptManager->getTasks($taskName) as $task) {
        if ($task->isEnabled() && \Deployer\Selector\Selector::apply($task->getSelector(), currentHost())) {
            invoke($task->getName());
        }
    }
}
