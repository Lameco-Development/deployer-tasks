<?php

namespace Deployer;

use Deployer\Exception\GracefulShutdownException;
use Deployer\Exception\RunException;

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';

require 'contrib/crontab.php';

// Ensure the lock file directory used by flock-wrapped cron jobs exists.
desc('Ensure cron lock directory exists');
task('lameco:ensure_cron_lock_dir', function (): void {
    run('mkdir -p {{deploy_path}}/tmp');
});

// Verify local branch matches deployment branch.
desc('Verify local branch matches deployment branch');
task('lameco:verify_deploy_branch', function (): void {
    $selectedHost = currentHost();
    if (! $selectedHost) {
        return;
    }

    $hostAlias = $selectedHost->getAlias();
    $hostName = $selectedHost->getHostname();
    $hostLabel = $hostAlias ?? $hostName ?? 'current host';
    $hostBranch = $selectedHost->get('branch');
    $stagingMatch = isStaging();
    if (empty($hostBranch)) {
        return;
    }

    $remoteRefs = trim(runLocally('git ls-remote --heads origin || true'));
    $remoteBranches = [];
    $releaseBranches = [];
    foreach (preg_split('/\r?\n/', $remoteRefs) as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (! isset($parts[1]) || ! str_starts_with($parts[1], 'refs/heads/')) {
            continue;
        }
        $branch = substr($parts[1], strlen('refs/heads/'));
        $remoteBranches[] = $branch;
        if (str_starts_with($branch, 'release/')) {
            $releaseBranches[] = $branch;
        }
    }

    if (! empty($remoteBranches) && ! in_array($hostBranch, $remoteBranches, true)) {
        $message = 'Configured branch "' . $hostBranch . '" for ' . $hostLabel . ' does not exist on origin.';
        error($message);
        throw new GracefulShutdownException($message);
    }

    if ($stagingMatch && ! empty($releaseBranches) && ! in_array($hostBranch, $releaseBranches, true)) {
        $message = 'Release branches exist on origin, but ' . $hostLabel .
            ' is not configured to deploy a release/* branch. Set the host branch to a release/* value.';
        error($message);
        throw new GracefulShutdownException($message);
    }

    $localBranch = trim(runLocally('git rev-parse --abbrev-ref HEAD'));
    if ($localBranch === 'HEAD') {
        $message = 'Local checkout is detached. Switch to a branch before deploying.';
        error($message);
        throw new GracefulShutdownException($message);
    }

    if ($localBranch !== $hostBranch) {
        $message = 'Local branch "' . $localBranch . '" does not match deployment branch "' . $hostBranch .
            '" for ' . $hostLabel . '.';
        error($message);
        throw new GracefulShutdownException($message);
    }

    // With local_archive the deploy ships this machine's branch and the asset build uses this
    // working tree, so both must match origin. In CI the workflow checks out the exact commit.
    if (! runsInCi()) {
        $problem = targetProblem((string) get('target'), $hostBranch);
        if ($problem === null) {
            // A failed fetch must stop gracefully: an ordinary failure would run the project's
            // deploy:failed hooks, such as deploy:unlock on the servers.
            try {
                runLocally('git fetch --quiet origin ' . escapeshellarg($hostBranch));
            } catch (RunException $exception) {
                $problem = 'Could not fetch "' . $hostBranch . '" from origin, so it is unknown whether this checkout matches it: ' .
                    trim($exception->getErrorOutput());
            }
        }
        $problem ??= localCheckoutProblem(
            $hostBranch,
            trim(runLocally('git rev-parse HEAD')),
            trim(runLocally('git rev-parse --verify --quiet ' . escapeshellarg('refs/remotes/origin/' . $hostBranch) . ' || true')),
            runLocally('git status --porcelain'),
        );
        if ($problem !== null) {
            error($problem);
            throw new GracefulShutdownException($problem);
        }
    }
})->limit(1); // one host at a time: parallel fetches into one checkout collide ("cannot lock ref")

// Download remote database and import locally.
desc('Download remote database and import locally');
task('lameco:db_download', function (): void {
    within('{{deploy_path}}/shared', function (): void {
        writeln('Reading remote .env file...');
        $remoteEnvContent = run('cat .env');
        $remoteEnv = fetchEnv($remoteEnvContent);

        [$remoteDatabaseUser, $remoteDatabasePassword, $remoteDatabaseName] = extractDbCredentials($remoteEnv);

        if (! isset($remoteDatabaseUser, $remoteDatabasePassword, $remoteDatabaseName)) {
            error('Could not extract remote database credentials.');
            return;
        }

        $dumpFile = 'current_' . $remoteDatabaseName . '.sql.gz';
        set('dump_file', $dumpFile);

        $remotePath = '{{deploy_path}}/shared/{{dump_file}}';
        $localPath = '{{lameco_dump_dir}}/{{dump_file}}';
        $remotePathArg = escapeshellarg($dumpFile);

        writeln('Creating remote database dump...');
        $remoteUserArg = escapeshellarg($remoteDatabaseUser);
        $remotePassEnv = escapeshellarg($remoteDatabasePassword);
        $remoteDbArg = escapeshellarg($remoteDatabaseName);
        run('MYSQL_PWD=' . $remotePassEnv . ' mariadb-dump --quick --single-transaction -u ' . $remoteUserArg . ' ' . $remoteDbArg . ' | gzip > ' . $remotePathArg);

        writeln('Downloading database dump to local path: ' . $localPath . '...');
        download($remotePath, $localPath);

        writeln('Removing remote database dump...');
        run('rm ' . $remotePathArg);
    });

    $localPath = '{{lameco_dump_dir}}/{{dump_file}}';
    $localPathArg = escapeshellarg($localPath);

    writeln('Importing database from local dump: ' . $localPath . '...');

    writeln('Reading local .env file...');
    $localEnvContent = file_get_contents('.env');
    $localEnv = fetchEnv($localEnvContent);

    [$localDatabaseUser, $localDatabasePassword, $localDatabaseName] = extractDbCredentials($localEnv);

    if (! isset($localDatabaseUser, $localDatabasePassword, $localDatabaseName)) {
        error('Could not extract local database credentials.');
        return;
    }

    writeln('Creating local database if it does not exist...');
    $localUserArg = escapeshellarg((string) $localDatabaseUser);
    $localPassEnv = escapeshellarg((string) $localDatabasePassword);
    $localDbName = str_replace('`', '``', $localDatabaseName);
    $createSql = 'DROP DATABASE IF EXISTS `' . $localDbName . '`; CREATE DATABASE `' . $localDbName . '`;';
    runLocally('MYSQL_PWD=' . $localPassEnv . ' mariadb -u ' . $localUserArg . ' -e ' . escapeshellarg($createSql));

    writeln('Importing database dump into local database...');
    runLocally('gunzip -c ' . $localPathArg . ' | MYSQL_PWD=' . $localPassEnv . ' mariadb -u ' . $localUserArg . ' ' . escapeshellarg((string) $localDatabaseName));

    writeln('Removing local dump file...');
    runLocally('rm ' . $localPathArg);
});

// Download remote database credentials.
desc('Download remote database credentials');
task('lameco:db_credentials', function (): void {
    within('{{deploy_path}}/shared', function (): void {
        $envContent = run('cat .env');
        $env = fetchEnv($envContent);

        [$remoteDatabaseUser, $remoteDatabasePassword] = extractDbCredentials($env);

        if (! isset($remoteDatabaseUser, $remoteDatabasePassword)) {
            writeln('Could not extract remote database credentials.');
            return;
        }

        writeln('Remote database username: ' . $remoteDatabaseUser);
        writeln('Remote database password: ' . $remoteDatabasePassword);
    });
});

// Open the remote database in Sequel Ace via SSH tunnel.
desc('Open the remote database in Sequel Ace via SSH tunnel');
task('lameco:db_open', function (): void {
    if (PHP_OS_FAMILY !== 'Darwin') {
        error('lameco:db_open requires macOS (uses the `open` command and Sequel Ace URL scheme).');
        return;
    }

    $host = currentHost();
    if (! $host) {
        error('No host selected.');
        return;
    }

    $sshHost = $host->getHostname();
    $sshUser = $host->getRemoteUser();
    $sshPort = $host->getPort() ?: 22;

    if (! $sshHost || ! $sshUser) {
        error('Host is missing hostname or remote user.');
        return;
    }

    $sshKey = resolveSshIdentityFile($host);
    if ($sshKey === null) {
        error('Could not find an SSH identity file. Set `identity_file` on the host, or place a key at ~/.ssh/id_ed25519 or ~/.ssh/id_rsa.');
        return;
    }

    within('{{deploy_path}}/shared', function () use ($sshHost, $sshPort, $sshUser, $sshKey): void {
        $envContent = run('cat .env');
        $env = fetchEnv($envContent);

        [$dbUser, $dbPass, $dbName] = extractDbCredentials($env);
        if (! isset($dbUser, $dbPass, $dbName)) {
            error('Could not extract remote database credentials.');
            return;
        }

        [$dbHost, $dbPort] = extractDbHostPort($env);
        $dbHost ??= '127.0.0.1';
        $dbPort ??= 3306;

        $query = http_build_query([
            'ssh_host' => $sshHost,
            'ssh_port' => $sshPort,
            'ssh_user' => $sshUser,
            'ssh_keyLocation' => $sshKey,
            'ssh_keyLocationEnabled' => '1',
        ], '', '&', PHP_QUERY_RFC3986);

        $url = 'mysql://'
            . rawurlencode((string) $dbUser) . ':' . rawurlencode((string) $dbPass)
            . '@' . $dbHost . ':' . $dbPort
            . '/' . rawurlencode((string) $dbName)
            . '?' . $query;

        writeln('Opening connection in Sequel Ace...');
        runLocally('open ' . escapeshellarg($url));
    });
});

// Upload a local database dump to remote and import it.
desc('Upload local database dump to remote and import it');
task('lameco:db_upload', function (): void {
    $dumpDir = get('lameco_dump_dir');

    if (has('dump_file')) {
        $dumpFile = get('dump_file');
    } else {
        $dumpFiles = glob($dumpDir . '/current_*.sql.gz') ?: [];

        if (empty($dumpFiles)) {
            error('No dump file found in ' . $dumpDir . '. Please ensure a dump file exists or set dump_file explicitly.');
            return;
        }

        usort($dumpFiles, fn (string $a, string $b): int => (int) filemtime($b) - (int) filemtime($a));

        $dumpFile = basename($dumpFiles[0]);
    }

    $localPath = $dumpDir . '/' . $dumpFile;

    if (! file_exists($localPath)) {
        error('Local dump file not found: ' . $localPath);
        return;
    }

    within('{{deploy_path}}/shared', function () use ($dumpFile, $localPath): void {
        writeln('Reading remote .env file...');
        $remoteEnvContent = run('cat .env');
        $remoteEnv = fetchEnv($remoteEnvContent);

        [$remoteDatabaseUser, $remoteDatabasePassword, $remoteDatabaseName] = extractDbCredentials($remoteEnv);

        if (! isset($remoteDatabaseUser, $remoteDatabasePassword, $remoteDatabaseName)) {
            error('Could not extract remote database credentials.');
            return;
        }

        $remotePath = '{{deploy_path}}/shared/' . $dumpFile;
        $remotePathArg = escapeshellarg($dumpFile);

        writeln('Uploading database dump to remote: ' . $remotePath . '...');
        upload($localPath, $remotePath);

        writeln('Creating remote database...');
        $remoteUserArg = escapeshellarg($remoteDatabaseUser);
        $remotePassEnv = escapeshellarg($remoteDatabasePassword);
        $remoteDbName = str_replace('`', '``', $remoteDatabaseName);
        $createSql = 'DROP DATABASE IF EXISTS `' . $remoteDbName . '`; CREATE DATABASE `' . $remoteDbName . '`;';
        run('MYSQL_PWD=' . $remotePassEnv . ' mariadb -u ' . $remoteUserArg . ' -e ' . escapeshellarg($createSql));

        writeln('Importing database dump into remote database...');
        $remoteDbArg = escapeshellarg($remoteDatabaseName);
        run('gunzip -c ' . $remotePathArg . ' | MYSQL_PWD=' . $remotePassEnv . ' mariadb -u ' . $remoteUserArg . ' ' . $remoteDbArg);

        writeln('Removing remote dump file...');
        run('rm ' . $remotePathArg);
    });

    writeln('Removing local dump file...');
    runLocally('rm ' . escapeshellarg($localPath));
});

// Download directories from remote to local.
desc('Download directories from remote to local');
task('lameco:download', function (): void {
    $downloadDirs = get('lameco_download_dirs');

    if (empty($downloadDirs)) {
        writeln('No download directories configured.');
        return;
    }

    writeln('Downloading directories from remote to local...');

    foreach ($downloadDirs as $dir) {
        $remoteDir = '{{deploy_path}}/shared/' . $dir . '/';
        $localDir = $dir . '/';

        writeln('Downloading directory: ' . $dir . '...');
        download($remoteDir, $localDir, [
            'options' => ['--copy-links'],
        ]);
    }
});

// Upload directories from local to remote.
desc('Upload directories from local to remote');
task('lameco:upload', function (): void {
    $uploadDirs = get('lameco_upload_dirs');

    if (empty($uploadDirs)) {
        writeln('No upload directories configured.');
        return;
    }

    writeln('Uploading directories from local to remote...');

    foreach ($uploadDirs as $dir) {
        $localDir = $dir . '/';
        $remoteDir = '{{deploy_path}}/shared/' . $dir;

        writeln('Uploading directory: ' . $dir . '...');
        upload($localDir, $remoteDir);
    }
});

// Sync database and files from one host to another via SSH streaming.
desc('Sync database and files from one host to another');
task('lameco:sync', function (): void {
    $deployer = Deployer::get();

    $hostAliases = array_keys($deployer->hosts->all());

    if (count($hostAliases) < 1) {
        error('At least one host must be configured to use lameco:sync.');
        return;
    }

    // Group hosts by environment so the list always reads local, then staging
    // host(s), then production and any other host(s) — each group keeping its
    // deploy.php declaration order.
    $stagingHosts = [];
    $otherHosts = [];
    foreach ($hostAliases as $alias) {
        if (hostIsStaging($deployer->hosts->get($alias))) {
            $stagingHosts[] = $alias;
        } else {
            $otherHosts[] = $alias;
        }
    }

    // The local machine is always available as an endpoint, alongside the hosts.
    $endpoints = ['local', ...$stagingHosts, ...$otherHosts];

    // Default to the typical production -> staging flow for safety: source is the
    // first non-staging (production-like) host, destination is the first staging
    // host. Falls back to local when no host of that kind is configured.
    $defaultSource = $otherHosts !== [] ? (int) array_search($otherHosts[0], $endpoints, true) : 0;
    $defaultDestination = $stagingHosts !== [] ? (int) array_search($stagingHosts[0], $endpoints, true) : 0;

    $syncScope = (string) askChoice('Select what to sync:', [
        'Database and files',
        'Database only',
        'Files only',
    ], 0);

    $syncDb = $syncScope !== 'Files only';
    $syncFiles = $syncScope !== 'Database only';

    $source = (string) askChoice('Select source (data will be copied FROM here):', $endpoints, $defaultSource);
    $destination = (string) askChoice('Select destination (data will be written TO here):', $endpoints, $defaultDestination);

    if ($source === $destination) {
        error('Source and destination must be different.');
        return;
    }

    // A null host represents the local endpoint.
    $sourceHost = $source === 'local' ? null : $deployer->hosts->get($source);
    $destHost = $destination === 'local' ? null : $deployer->hosts->get($destination);

    if ($syncDb && $syncFiles) {
        $scopeWarning = 'The database and uploaded files on the destination';
    } elseif ($syncDb) {
        $scopeWarning = 'The database on the destination';
    } else {
        $scopeWarning = 'The uploaded files on the destination';
    }

    writeln('');
    writeln('╔══════════════════════════════════════════════════════════════╗');
    writeln('║                                                              ║');
    writeln('║   ⚠  THIS WILL OVERWRITE DATA ON THE DESTINATION HOST       ║');
    writeln('║                                                              ║');
    writeln('║   Source:       ' . str_pad($source, 45) . '  ║');
    writeln('║   Destination:  ' . str_pad($destination, 45) . '  ║');
    writeln('║   Scope:        ' . str_pad($syncScope, 45) . '  ║');
    writeln('║                                                              ║');
    writeln('║   ' . str_pad($scopeWarning, 59) . '║');
    writeln('║   will be permanently overwritten. This cannot be undone.   ║');
    writeln('║                                                              ║');
    writeln('╚══════════════════════════════════════════════════════════════╝');
    writeln('');

    if (! askConfirmation('Are you absolutely sure you want to proceed?', false)) {
        writeln('Sync cancelled.');
        return;
    }

    // Stream database from source to destination via local pipe.
    if ($syncDb) {
        writeln('');
        writeln('→ Reading database credentials...');

        [$sourceDbUser, $sourceDbPassword, $sourceDbName] = readEndpointDbCredentials($sourceHost);

        if (! isset($sourceDbUser, $sourceDbPassword, $sourceDbName)) {
            error('Could not extract database credentials from source (' . $source . ').');
            return;
        }

        [$destDbUser, $destDbPassword, $destDbName] = readEndpointDbCredentials($destHost);

        if (! isset($destDbUser, $destDbPassword, $destDbName)) {
            error('Could not extract database credentials from destination (' . $destination . ').');
            return;
        }

        writeln('→ Preparing destination database...');
        $destDbNameEscaped = str_replace('`', '``', $destDbName);
        $createSql = 'DROP DATABASE IF EXISTS `' . $destDbNameEscaped . '`; CREATE DATABASE `' . $destDbNameEscaped . '`;';
        $prepCmd = 'MYSQL_PWD=' . escapeshellarg((string) $destDbPassword)
            . ' mariadb -u ' . escapeshellarg((string) $destDbUser)
            . ' -e ' . escapeshellarg($createSql);
        runLocally(wrapEndpointCommand($destHost, $prepCmd));

        writeln('→ Streaming database from ' . $source . ' to ' . $destination . '...');
        $dumpCmd = 'MYSQL_PWD=' . escapeshellarg((string) $sourceDbPassword)
            . ' mariadb-dump --quick --single-transaction -u ' . escapeshellarg((string) $sourceDbUser)
            . ' ' . escapeshellarg((string) $sourceDbName) . ' | gzip';
        $importCmd = 'gunzip | MYSQL_PWD=' . escapeshellarg((string) $destDbPassword)
            . ' mariadb -u ' . escapeshellarg((string) $destDbUser)
            . ' ' . escapeshellarg((string) $destDbName);
        runLocallyWithoutTimeout(
            wrapEndpointCommand($sourceHost, $dumpCmd) . ' | ' . wrapEndpointCommand($destHost, $importCmd),
        );
    }

    // Stream files from source to destination via tar pipe.
    if ($syncFiles) {
        $resolveDownloadDirs = static fn (): array => array_map(
            parse(...),
            get('lameco_download_dirs'),
        );

        if ($sourceHost instanceof \Deployer\Host\Host) {
            $downloadDirs = [];
            on($sourceHost, function () use (&$downloadDirs, $resolveDownloadDirs): void {
                $downloadDirs = $resolveDownloadDirs();
            });
        } else {
            $downloadDirs = $resolveDownloadDirs();
        }

        $sourceSharedPath = getEndpointSharedPath($sourceHost);
        $destSharedPath = getEndpointSharedPath($destHost);

        if (empty($downloadDirs)) {
            writeln('No directories configured for sync.');
        } else {
            foreach ($downloadDirs as $dir) {
                writeln('');
                writeln('→ Streaming directory ' . $dir . ' from ' . $source . ' to ' . $destination . '...');

                $mkdirCmd = 'mkdir -p ' . escapeshellarg($destSharedPath . '/' . $dir);
                runLocally(wrapEndpointCommand($destHost, $mkdirCmd));

                $tarSource = 'tar czf - -C ' . escapeshellarg($sourceSharedPath) . ' ' . escapeshellarg($dir);
                $tarDest = 'tar xzf - -C ' . escapeshellarg($destSharedPath);
                runLocallyWithoutTimeout(
                    wrapEndpointCommand($sourceHost, $tarSource) . ' | ' . wrapEndpointCommand($destHost, $tarDest),
                );
            }
        }
    }

    // Restart services on the destination (remote destinations only).
    if ($destHost instanceof \Deployer\Host\Host) {
        writeln('');
        writeln('→ Restarting PHP on ' . $destination . '...');
        on($destHost, function (): void {
            invoke('lameco:restart_php');
        });

        writeln('→ Restarting Supervisor on ' . $destination . '...');
        on($destHost, function (): void {
            invoke('lameco:restart_supervisor');
        });
    }

    writeln('');
    writeln('✔ Sync from ' . $source . ' to ' . $destination . ' completed.');
})->once();

// Build local assets.
desc('Build local assets');
task('lameco:build_assets', function (): void {
    writeln('Loading Node.js version from .nvmrc...');

    if (! file_exists('.nvmrc')) {
        throw new \RuntimeException('.nvmrc file not found.');
    }

    $nodeVersion = trim(file_get_contents('.nvmrc'));
    if ($nodeVersion === '') {
        throw new \RuntimeException('.nvmrc file is empty.');
    }

    writeln('Using Node.js version: ' . $nodeVersion);

    $nodeVersionArg = escapeshellarg($nodeVersion);
    $nvmInit = 'export NVM_DIR="${NVM_DIR:-$HOME/.nvm}" && [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"';
    $runWithNvm = function (string $command) use ($nvmInit, $nodeVersionArg): string {
        $fullCommand = $nvmInit . ' && nvm use ' . $nodeVersionArg . ' >/dev/null && ' . $command;
        return 'bash -lc ' . escapeshellarg($fullCommand);
    };

    writeln('Checking if Node.js version is already installed...');

    $nodeIsInstalled = testLocally('bash -lc ' . escapeshellarg(
        $nvmInit . ' && [ "$(nvm version ' . $nodeVersionArg . ')" != "N/A" ]'
    ));

    if ($nodeIsInstalled) {
        writeln('Node.js version is already installed.');
    } else {
        writeln('Node.js version is not installed. Installing...');
        runLocally('bash -lc ' . escapeshellarg($nvmInit . ' && nvm install ' . $nodeVersionArg));
    }

    if (nodeSupportsCorepack($nodeVersion)) {
        writeln('Enabling Corepack...');
        runLocally($runWithNvm('corepack enable'));
    }

    $packageManager = resolvePackageManager();
    writeln('Using package manager: ' . $packageManager);

    writeln('Installing dependencies...');
    runLocally($runWithNvm($packageManager . ' install'));

    $buildFlags = trim((string) get('lameco_assets_build_flags'));
    // npm swallows script arguments unless they follow `--`; yarn and pnpm pass them
    // through as-is and would treat the separator as an argument of its own.
    if ($buildFlags !== '' && $packageManager === 'npm') {
        $buildFlags = '-- ' . $buildFlags;
    }

    writeln('Building assets...');
    runLocally($runWithNvm(trim($packageManager . ' run build ' . $buildFlags)));
})->once();

// Upload built assets to remote.
desc('Upload built assets to remote');
task('lameco:upload_assets', function (): void {
    $assetsDirs = get('lameco_assets_dirs');
    $assetsFiles = get('lameco_assets_files');

    if (empty($assetsDirs) && empty($assetsFiles)) {
        writeln('No assets directories or files configured.');
        return;
    }

    writeln('Uploading built assets from local to remote...');

    // Upload directories
    if (! empty($assetsDirs)) {
        foreach ($assetsDirs as $dir) {
            $localDir = $dir . '/';
            $remoteDir = '{{release_path}}/' . $dir;

            writeln('Uploading assets directory: ' . $dir . '...');
            upload($localDir, $remoteDir);
            run('chmod -R 755 ' . $remoteDir);
        }
    }

    // Upload individual files
    if (! empty($assetsFiles)) {
        foreach ($assetsFiles as $file) {
            $localFile = $file;
            $remoteFile = '{{release_path}}/' . $file;

            writeln('Uploading assets file: ' . $file . '...');
            upload($localFile, $remoteFile);
        }
    }
});

// Restart php-fpm service.
desc('Restart php-fpm service');
task('lameco:restart_php', function (): void {
    if (! get('lameco_restart_php')) {
        writeln('php-fpm is not enabled for this project.');
        return;
    }

    $config = get('lameco_php_config');

    if (! $config) {
        writeln('No php-fpm config configured.');
        return;
    }

    writeln('Restarting php-fpm service...');

    writeln('Restarting php-fpm config: ' . $config . '...');
    run('sudo systemctl restart ' . escapeshellarg($config));
});

// Restart supervisor.
desc('Restart supervisor');
task('lameco:restart_supervisor', function (): void {
    if (! get('lameco_restart_supervisor')) {
        writeln('Supervisor is not enabled for this project.');
        return;
    }

    $supervisorConfigs = get('lameco_supervisor_configs');

    if (empty($supervisorConfigs)) {
        writeln('No supervisor configs configured.');
        return;
    }

    writeln('Restarting supervisor...');

    foreach ($supervisorConfigs as $config) {
        writeln('Restarting supervisor config: ' . $config . '...');
        $configPath = '/etc/projects/supervisor/' . $config;
        run('supervisorctl -c ' . escapeshellarg($configPath) . ' restart all');
    }
});

// Update .htpasswd for staging environments.
desc('Update .htpasswd for staging environments');
task('lameco:update_htpasswd', function (): void {
    $selectedHost = currentHost();
    if (! $selectedHost) {
        return;
    }

    // Check if this is a staging environment
    if (! isStaging()) {
        writeln('Skipping .htpasswd update - not a staging environment.');
        return;
    }

    $httpUser = get('http_user');

    if (! $httpUser) {
        error('http_user variable is not set.');
        return;
    }

    writeln('Updating .htpasswd for staging environment...');

    $htpasswdPath = '/projects/' . $httpUser . '/.local/nginx/.htpasswd';
    $username = 'lameco';

    // Generate bcrypt hash of the http_user (password)
    writeln('Generating bcrypt hash for password...');
    $hashedPassword = run('mkpasswd -m bcrypt ' . escapeshellarg($httpUser));

    // Ensure the directory exists
    run('mkdir -p ' . escapeshellarg('/projects/' . $httpUser . '/.local/nginx'));

    // Create or update the .htpasswd file
    $htpasswdEntry = $username . ':' . trim($hashedPassword);

    // Check if the file exists and if the entry is already correct
    $fileExists = test('[ -f "' . $htpasswdPath . '" ]');

    // Write the .htpasswd entry
    run('echo ' . escapeshellarg($htpasswdEntry) . ' > ' . escapeshellarg($htpasswdPath));
    writeln('.htpasswd updated successfully at: ' . $htpasswdPath);
});

// Deactivate a staging environment.
desc('Deactivate staging environment');
task('lameco:deactivate', function (): void {
    if (! isStaging()) {
        throw new GracefulShutdownException('This task can only be run on staging environments.');
    }

    $httpUser = get('http_user');
    $publicDir = get('lameco_public_dir');

    // Clear warning
    writeln('');
    writeln('╔══════════════════════════════════════════════════════════════╗');
    writeln('║                                                              ║');
    writeln('║   ⚠  STAGING OMGEVING WORDT GEDEACTIVEERD                   ║');
    writeln('║                                                              ║');
    writeln('║   Host:  ' . str_pad(currentHost()->getAlias() ?? currentHost()->getHostname(), 48) . '  ║');
    writeln('║   User:  ' . str_pad((string) $httpUser, 48) . '  ║');
    writeln('║                                                              ║');
    writeln('║   Dit zal de staging omgeving volledig uitschakelen.         ║');
    writeln('║   De site wordt vervangen door een placeholder pagina.      ║');
    writeln('║                                                              ║');
    writeln('╚══════════════════════════════════════════════════════════════╝');
    writeln('');

    if (! askConfirmation('Weet je zeker dat je wilt doorgaan?', false)) {
        writeln('Geannuleerd.');
        return;
    }

    $wipeDatabase = askConfirmation('Database wissen?', true);
    $wipeShared = askConfirmation('Shared directories wissen? (.env wordt altijd behouden)', false);

    writeln('');
    writeln('Samenvatting:');
    writeln('  - Cronjobs verwijderen:       ja');
    writeln('  - Supervisor stoppen:          ja');
    writeln('  - Database wissen:            ' . ($wipeDatabase ? 'ja' : 'nee'));
    writeln('  - Shared directories wissen:  ' . ($wipeShared ? 'ja' : 'nee'));
    writeln('  - Placeholder pagina plaatsen: ja');
    writeln('  - PHP-FPM herstarten:          ja');
    writeln('');

    if (! askConfirmation('Bevestig deactivatie', false)) {
        writeln('Geannuleerd.');
        return;
    }

    // 1. Remove cronjobs
    writeln('');
    writeln('→ Cronjobs verwijderen...');
    run('crontab -r || true');
    writeln('  Cronjobs verwijderd.');

    // 2. Stop supervisor
    writeln('');
    writeln('→ Supervisor stoppen...');
    $supervisorConfigs = get('lameco_supervisor_configs');
    if (! empty($supervisorConfigs)) {
        foreach ($supervisorConfigs as $config) {
            $configPath = '/etc/projects/supervisor/' . $config;
            run('supervisorctl -c ' . escapeshellarg($configPath) . ' stop all || true');
            writeln('  Gestopt: ' . $config);
        }
    } else {
        writeln('  Geen supervisor configs gevonden.');
    }

    // 3. Wipe database
    if ($wipeDatabase) {
        writeln('');
        writeln('→ Database wissen...');
        within('{{deploy_path}}/shared', function (): void {
            if (! test('[ -f .env ]')) {
                writeln('  Geen .env gevonden, database overgeslagen.');
                return;
            }
            $envContent = run('cat .env');
            $env = fetchEnv($envContent);
            [$dbUser, $dbPassword, $dbName] = extractDbCredentials($env);

            if (! isset($dbUser, $dbPassword, $dbName)) {
                writeln('  Kan database credentials niet uitlezen, overgeslagen.');
                return;
            }

            $userArg = escapeshellarg($dbUser);
            $passEnv = escapeshellarg($dbPassword);
            $dbArg = escapeshellarg($dbName);

            // Drop all tables but keep the database itself
            $dropCmd = 'MYSQL_PWD=' . $passEnv . ' mariadb-dump --no-data -u ' . $userArg . ' ' . $dbArg
                . ' | grep "^DROP"'
                . ' | (echo "SET FOREIGN_KEY_CHECKS=0;"; cat; echo "SET FOREIGN_KEY_CHECKS=1;")'
                . ' | MYSQL_PWD=' . $passEnv . ' mariadb -u ' . $userArg . ' ' . $dbArg;
            run($dropCmd);
            writeln('  Alle tabellen in "' . $dbName . '" verwijderd.');
        });
    }

    // 4. Wipe shared directory contents (always keep .env, keep directories themselves)
    if ($wipeShared) {
        writeln('');
        writeln('→ Shared directories legen (.env wordt behouden)...');
        $sharedPath = '{{deploy_path}}/shared';

        // Remove everything except .env (Deployer recreates shared dirs on next deploy)
        run('find ' . $sharedPath . ' -mindepth 1 ! -name .env -delete || true');
        writeln('  Shared directories geleegd.');
    }

    // 5. Replace site with placeholder page
    writeln('');
    writeln('→ Placeholder pagina plaatsen...');
    // Remove Deployer directories (current, releases, .dep)
    run('rm -rf {{deploy_path}}/current');
    run('rm -rf {{deploy_path}}/releases');
    run('rm -rf {{deploy_path}}/.dep');

    // Check for old Capistrano directories
    $capistranoItems = ['repo', 'revisions.log'];
    $foundCapistrano = [];
    foreach ($capistranoItems as $item) {
        if (test('[ -e {{deploy_path}}/' . $item . ' ]')) {
            $foundCapistrano[] = $item;
        }
    }

    if (! empty($foundCapistrano)) {
        writeln('');
        writeln('  Oude Capistrano bestanden gevonden:');
        foreach ($foundCapistrano as $item) {
            writeln('    - ' . $item);
        }

        if (askConfirmation('Capistrano bestanden verwijderen?', true)) {
            foreach ($foundCapistrano as $item) {
                run('rm -rf {{deploy_path}}/' . $item);
            }
            writeln('  Capistrano bestanden verwijderd.');
        }
    }

    // Create a real current directory (not a symlink) with placeholder
    $placeholderPath = '{{deploy_path}}/current/' . $publicDir;
    run('mkdir -p ' . $placeholderPath);

    $placeholderHtml = <<<'HTML'
        <!DOCTYPE html>
        <html lang="nl">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Staging niet actief</title>
            <style>
                * { margin: 0; padding: 0; box-sizing: border-box; }
                body {
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                    min-height: 100vh;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    background: #f5f5f5;
                    color: #333;
                }
                .container {
                    text-align: center;
                    padding: 2rem;
                }
                h1 {
                    font-size: 1.5rem;
                    font-weight: 600;
                    margin-bottom: 0.5rem;
                }
                p {
                    color: #666;
                    font-size: 1rem;
                }
            </style>
        </head>
        <body>
            <div class="container">
                <h1>Staging omgeving niet actief</h1>
                <p>Dit is een Lameco staging omgeving die niet in gebruik is.</p>
            </div>
        </body>
        </html>
        HTML;

    $encodedHtml = base64_encode($placeholderHtml);
    run('echo ' . escapeshellarg($encodedHtml) . ' | base64 -d > ' . $placeholderPath . '/index.html');
    writeln('  Placeholder pagina geplaatst.');

    // 6. Restart PHP-FPM
    writeln('');
    writeln('→ PHP-FPM herstarten...');
    $phpConfig = get('lameco_php_config');
    if ($phpConfig) {
        run('sudo systemctl restart ' . escapeshellarg($phpConfig));
        writeln('  PHP-FPM herstart: ' . $phpConfig);
    } else {
        writeln('  Geen PHP-FPM config gevonden.');
    }

    writeln('');
    writeln('✔ Staging omgeving is gedeactiveerd.');
    writeln('  Weer activeren: dep lameco:sync (productie naar staging, database en bestanden), daarna een deploy.');
});

// The first deploy after lameco:deactivate finds a plain directory at {{current_path}}, where Deployer expects its
// symlink: the placeholder page, or an empty docroot that the hosting panel puts back as soon as that directory is
// removed. deploy:setup stops on such a directory, and removing it by hand does not help while the panel recreates
// it. Its contents move into a stub release instead, so visitors keep seeing the placeholder until deploy:symlink
// switches to the new release.
desc('Prepare current_path for the first deploy after lameco:deactivate');
task('lameco:prepare_current', function (): void {
    if (! test('[ -d {{current_path}} ] && [ ! -L {{current_path}} ]')) {
        return;
    }

    $placeholderFile = get('lameco_public_dir') . '/index.html';
    $state = classifyCurrentDirectory(
        run('cd {{current_path}} && find . -type f | head -n 2'),
        './' . $placeholderFile,
        // The <title> of the page that lameco:deactivate writes.
        test('grep -qs ' . escapeshellarg('Staging niet actief') . ' {{current_path}}/' . escapeshellarg($placeholderFile)),
    );

    if ($state === 'other') {
        // Real content: leave it to deploy:setup, which stops and explains.
        return;
    }

    writeln($state === 'placeholder'
        ? 'Moving the lameco:deactivate placeholder at {{current_path}} into a stub release.'
        : 'Moving the empty docroot at {{current_path}} into a stub release.');

    $stub = escapeshellarg('releases/' . get('lameco_stub_release'));
    // {{current_path}} is missing only between the rm and the ln, too short for the panel to recreate it.
    run(
        'cd {{deploy_path}} && rm -rf ' . $stub . ' && mkdir -p ' . $stub . ' && cp -a {{current_path}}/. ' . $stub
        . ' && rm -rf {{current_path}} && ln -s ' . $stub . ' {{current_path}}',
    );
});

desc('Remove the stub release once a real release is live');
task('lameco:remove_stub_release', function (): void {
    $stub = escapeshellarg('releases/' . get('lameco_stub_release'));

    // Kept while {{current_path}} still resolves to it.
    run(
        'cd {{deploy_path}} && if [ -d ' . $stub . ' ] && ! [ {{current_path}} -ef ' . $stub . ' ]; then rm -rf '
        . $stub . '; fi',
    );
});

desc('Warn when Formie uploads are still stored in the webroot');
task('lameco:warn_webroot_formie_uploads', function (): void {
    if (
        get('lameco_project_type') === 'craftcms'
        && usesWebrootFormieUploads()
        && composerHasPackage('verbb/formie')
    ) {
        warning('Formie-uploads staan nog in de webroot; zie het ontwerp "Formie-uploads uit de webroot".');
    }
})->once();

desc('Refuse a normal deploy while the production hold is set');
task('lameco:hold:check', function (): void {
    $refusal = holdRefusal();
    if ($refusal === null) {
        return;
    }

    // A graceful stop skips the deploy:failed hooks, so release the lock this deploy took here. Nothing was
    // written yet, so nothing needs journaling.
    run('rm -f {{deploy_path}}/.dep/deploy.lock');
    throw new GracefulShutdownException($refusal);
});

// The hold can be set while a deploy runs (lameco:hold:set does not wait for the deploy lock). Checked again as the
// last step before the switch, under the publication mutex that lameco:hold:set and lameco:hold:clear take too. The
// mutex stays taken through deploy:symlink (lameco:hold:release frees it right after, or on failure), so a hold is
// either seen here or set after the switch; lameco:hold:set waits up to 30 seconds for it.
desc('Refuse to publish when the production hold was set during this deploy');
task('lameco:hold:recheck', function (): void {
    $token = bin2hex(random_bytes(8));
    run('mkdir -p {{deploy_path}}/shared/.dep && { ' . acquireMutexCommand(holdLockPath(), $token) . '}');
    set('lameco_hold_lock_token', $token);

    $refusal = holdRefusal();
    if ($refusal === null) {
        return;
    }

    // Migrations may have run already: fail (so lameco:journal:failed journals the attempt with its migrations
    // result) instead of stopping gracefully. The deploy lock is released by the failure hooks (lameco:hold:unlock_refused
    // or the project's own deploy:unlock), not here: a lock removed now could be taken by another run before a
    // project's deploy:unlock hook removes it again.
    set('lameco_hold_refused', true);
    throw new \RuntimeException($refusal . "\nThe release was not published.");
});

desc('Release the publication mutex taken by lameco:hold:recheck');
task('lameco:hold:release', function (): void {
    if (! has('lameco_hold_lock_token')) {
        return;
    }
    // Only our own: after five minutes another run may have taken over a mutex it considered stale.
    run('l=' . holdLockPath() . '; t=' . escapeshellarg((string) get('lameco_hold_lock_token')) . '; ' . releaseMutexCommand());
});

// The Craft recipe keeps the deploy lock on failure; a deploy refused by the hold must not, or the next deploy
// (a revert, a security fix) would stop at the lock. When the project releases the lock in its own deploy:failed
// hook, that hook does it, so the lock is removed exactly once.
desc('Release the deploy lock after lameco:hold:recheck refused to publish');
task('lameco:hold:unlock_refused', function (): void {
    if (! has('lameco_hold_refused')) {
        return;
    }
    $failureTasks = array_map(
        fn (\Deployer\Task\Task $task): string => $task->getName(),
        Deployer::get()->scriptManager->getTasks('deploy:failed'),
    );
    if (! in_array('deploy:unlock', $failureTasks, true)) {
        run('rm -f {{deploy_path}}/.dep/deploy.lock');
    }
});

desc('Set the production hold (reason via -o hold_reason=...)');
task('lameco:hold:set', function (): void {
    $reason = optionString('hold_reason');
    if ($reason === '') {
        throw new GracefulShutdownException('Pass a reason: -o hold_reason="..."');
    }

    $hold = json_encode([
        'reason' => $reason,
        'at' => date(DATE_ATOM),
        'user' => get('user'),
        'release' => test('[ -L {{current_path}} ]') ? basename(run('readlink {{current_path}}')) : null,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    run(holdMutation(
        'printf %s ' . escapeshellarg(base64_encode($hold)) . ' | base64 -d > "$d/production-hold.tmp.$$"'
        . ' && mv "$d/production-hold.tmp.$$" "$d/production-hold"',
    ));
    rawInfo('Production hold set: ' . $reason);
});

desc('Clear the production hold');
task('lameco:hold:clear', function (): void {
    if (! test('[ -f ' . holdPath() . ' ]')) {
        info('No production hold set.');
        return;
    }
    run(holdMutation('rm -f "$d/production-hold"'));
    info('Production hold cleared.');
});

// Remembers the release of this deploy while the deploy lock is held: the journal line is written at the very end
// (or on failure), after deploy:unlock, when {{deploy_path}}/release may already belong to the next deploy.
desc('Remember the release this deploy journals');
task('lameco:journal:begin', function (): void {
    if (! get('lameco_journal')) {
        return;
    }
    try {
        set('lameco_journal_release', basename(run('readlink {{deploy_path}}/release')));
    } catch (\Throwable $exception) {
        rawWarning('Journal: release not determined (' . failureSummary($exception) . '); this deploy is not journaled, so a rollback across it is refused.');
    }
});

// Static: compares the migration files of the new release with those of the live one (see
// migrationDetectionCommand()), so no task runs differently. Runs right before the switch, after composer install,
// while {{current_path}} still points at the live release. A deploy that stops before this step keeps "unknown".
desc('Detect whether this release brings migrations the live release did not have');
task('lameco:migrations:detect', function (): void {
    if (! get('lameco_journal')) {
        return;
    }
    try {
        $outcome = trim(run(migrationDetectionCommand(get('lameco_project_type'), '{{current_path}}', '{{release_path}}')));
    } catch (\Throwable $exception) {
        rawWarning('Journal: migrations not determined (' . failureSummary($exception) . '); the result is "unknown".');
        $outcome = 'unknown';
    }
    set('lameco_migrations', in_array($outcome, ['yes', 'no'], true) ? $outcome : 'unknown');
});

desc('Remember that this deploy published its release');
task('lameco:journal:published', function (): void {
    set('lameco_published', true);
});

// One line per deploy, written last (after the whole deploy, or on failure). Journal I/O never fails a deploy: a
// missing line only makes a later rollback across this release refuse.
desc('Journal this deploy');
task('lameco:journal:deploy', function (): void {
    if (! get('lameco_journal') || ! has('lameco_journal_release')) {
        return;
    }
    try {
        $release = (string) get('lameco_journal_release');
        $migrations = get('lameco_migrations', 'unknown');
        // A project's own migration task may read migrations from a directory the detection does not look at.
        if (unknownMigrationTasks(deployTaskNames(), get('lameco_project_type')) !== []) {
            $migrations = combineMigrations($migrations, 'unknown');
        }
        $lane = optionString('lane');
        appendJournal([
            'event' => 'deploy',
            'release' => $release,
            'sha' => trim(run('cat {{deploy_path}}/releases/' . escapeshellarg($release) . '/REVISION 2>/dev/null || true')) ?: null,
            'at' => date(DATE_ATOM),
            'lane' => $lane,
            'security' => isSecurityBoundary($lane, optionString('security_boundary')),
            'migrations' => $migrations,
            'status' => get('lameco_journal_failed', false) ? 'failed' : 'success',
            'published' => get('lameco_published', false),
        ]);
    } catch (\Throwable $exception) {
        rawWarning('Journal: this deploy was not recorded (' . failureSummary($exception) . '); a rollback across it is refused.');
    }
});

desc('Journal this deploy as failed');
task('lameco:journal:failed', function (): void {
    set('lameco_journal_failed', true);
    invoke('lameco:journal:deploy');
});

desc('Print the last journal line');
task('lameco:journal:last', function (): void {
    $lines = readJournal();
    output()->writeln(
        json_encode($lines === [] ? null : $lines[count($lines) - 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW,
    );
});

desc('Roll back to the previous release when no deploy since applied migrations (-o rollback_to=<release>)');
task('lameco:rollback', function (): void {
    // Throws when another deploy or rollback holds the lock, before the try: that lock is not ours to remove.
    invoke('deploy:lock');

    $problems = [];
    $target = '';
    $mutexToken = null;
    try {
        // Deployer's deploy:lock tests for the lock file, then writes it, so two runs can both get past it. The
        // publication mutex is taken atomically (noclobber), and a deploy holds it from its last hold check through
        // deploy:symlink: a deploy cannot publish while the rollback reads its evidence and switches, and the
        // rollback does not switch while a deploy publishes.
        $token = bin2hex(random_bytes(8));
        try {
            run('mkdir -p {{deploy_path}}/shared/.dep && { ' . acquireMutexCommand(holdLockPath(), $token) . '}');
        } catch (\Throwable $exception) {
            throw new GracefulShutdownException('lameco:rollback refused: another run holds the publication lock (' . failureSummary($exception) . ').');
        }
        $mutexToken = $token;

        $current = basename(run('readlink {{current_path}}'));
        $journal = readJournal();
        $releasesLogged = array_values(array_map(
            fn (array $entry): string => (string) ($entry['release_name'] ?? ''),
            array_filter(get('releases_log'), is_array(...)),
        ));
        $isReleaseName = fn (string $name): bool => preg_match('/^[A-Za-z0-9._-]+$/', $name) === 1 && $name !== '.' && $name !== '..';

        $target = optionString('rollback_to');
        if ($target === '') {
            // Not Deployer's rollback_candidate: that takes any older release directory, also one whose deploy
            // stopped before the switch. The newest release that was live, still exists and is not BAD_RELEASE.
            foreach (rollbackCandidates($journal, $releasesLogged, $current) as $candidate) {
                if ($isReleaseName($candidate)
                    && test('[ -d {{deploy_path}}/releases/' . $candidate . ' ] && [ ! -f {{deploy_path}}/releases/' . $candidate . '/BAD_RELEASE ]')) {
                    $target = $candidate;
                    break;
                }
            }
            if ($target === '') {
                throw new GracefulShutdownException('lameco:rollback refused: there is no earlier release that was live, still exists and is not marked BAD_RELEASE.');
            }
        }
        if (! $isReleaseName($target)) {
            throw new GracefulShutdownException('lameco:rollback refused: "' . $target . '" is no release name.');
        }
        if (! test('[ -d {{deploy_path}}/releases/' . $target . ' ]')) {
            throw new GracefulShutdownException('lameco:rollback refused: releases/' . $target . ' no longer exists (keep_releases).');
        }
        if (test('[ -f {{deploy_path}}/releases/' . $target . '/BAD_RELEASE ]')) {
            throw new GracefulShutdownException('lameco:rollback refused: release ' . $target . ' is marked BAD_RELEASE.');
        }
        $refusal = rollbackRefusal($journal, $releasesLogged, $current, $target);
        if ($refusal !== null) {
            throw new GracefulShutdownException('lameco:rollback refused: ' . $refusal . "\n"
                . 'Roll back with a revert PR and a new deploy instead, with a database restore if needed.');
        }

        // Deployer's rollback switches the symlink, then marks the current release BAD_RELEASE; with a candidate
        // that is not BAD_RELEASE it never prompts.
        set('rollback_candidate', $target);
        try {
            invoke('rollback');
        } catch (\Throwable $exception) {
            if (basename(run('readlink {{current_path}}')) !== $target) {
                throw new \RuntimeException('Deployer\'s rollback failed before the switch (' . failureSummary($exception) . '); nothing changed.');
            }
            $problems[] = 'rollback (' . failureSummary($exception) . ')';
        }
        if (basename(run('readlink {{current_path}}')) !== $target) {
            throw new \RuntimeException('After rollback, ' . get('current_path') . ' does not point at release ' . $target . '.');
        }
        // The switch is done: free the publication mutex before the aftercare, which can take longer than the 30
        // seconds lameco:hold:set and a deploy's last hold check wait for it.
        try {
            releaseRollbackMutex($mutexToken);
            $mutexToken = null;
        } catch (\Throwable $exception) {
            $problems[] = 'publication lock release (' . failureSummary($exception) . ')';
        }

        // Restart first: until then, PHP-FPM and queue workers of the rolled-back release keep running and could
        // fill the caches again right after they were cleared.
        $steps = [
            'lameco:restart_php' => fn () => invoke('lameco:restart_php'),
            'lameco:restart_supervisor' => fn () => invoke('lameco:restart_supervisor'),
        ];
        switch (get('lameco_project_type')) {
            case 'craftcms':
                // Templates compiled and data cached by the rolled-back release must not outlive it.
                $steps['craft clear-caches/compiled-templates'] = fn () => run('{{bin/php}} {{current_path}}/craft clear-caches/compiled-templates --interactive=0');
                $steps['craft clear-caches/data'] = fn () => run('{{bin/php}} {{current_path}}/craft clear-caches/data --interactive=0');
                $steps['craft blitz/cache/clear'] = function (): void {
                    if (test('[ -d {{current_path}}/vendor/putyourlightson/craft-blitz ]')) {
                        run('{{bin/php}} {{current_path}}/craft blitz/cache/clear --interactive=0');
                    }
                };
                break;
            case 'symfony':
            case 'kunstmaan':
                // As the recipe's deploy:cache:clear: the environment comes from the shared .env. Through
                // {{current_path}}, not {{bin/console}}: that resolves to a leftover release/ of a failed deploy.
                $steps['bin/console cache:clear'] = fn () => run('cd {{current_path}} && {{bin/php}} {{current_path}}/bin/console cache:clear --no-interaction');
                break;
            case 'laravel':
                // Only what lives in the shared storage/ and was written by the rolled-back release: compiled views
                // and the application cache. The config, route and event caches are in bootstrap/cache of each
                // release, built for that release when it was deployed; optimize:clear would delete the old
                // release's valid ones and leave it without them.
                $steps['artisan view:clear'] = fn () => run('cd {{current_path}} && {{bin/php}} {{current_path}}/artisan view:clear');
                $steps['artisan cache:clear'] = fn () => run('cd {{current_path}} && {{bin/php}} {{current_path}}/artisan cache:clear');
                break;
        }
        // With its hooks (project jobs added in before('crontab:sync')), each only when its host selection matches.
        $steps['crontab:sync'] = fn () => invokeWithHooks('crontab:sync');
        // Each step runs even when an earlier one fails: the old release is live already and needs all of them.
        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $exception) {
                $problems[] = $name . ' (' . failureSummary($exception) . ')';
                rawWarning('lameco:rollback: ' . $name . ' failed (' . failureSummary($exception) . ').');
            }
        }

        try {
            appendJournal([
                'event' => 'rollback',
                'from' => $current,
                'to' => $target,
                'at' => date(DATE_ATOM),
                'user' => get('user'),
                'problems' => $problems,
            ]);
        } catch (\Throwable $exception) {
            $problems[] = 'journal (' . failureSummary($exception) . ')';
        }
    } finally {
        // Also on a refusal or failure: nothing of this run stays behind.
        if ($mutexToken !== null) {
            try {
                releaseRollbackMutex($mutexToken);
            } catch (\Throwable $exception) {
                rawWarning('lameco:rollback: the publication lock was not released (' . failureSummary($exception) . '); it is taken over after five minutes.');
            }
        }
        run('rm -f {{deploy_path}}/.dep/deploy.lock');
    }

    if ($problems !== []) {
        throw new \RuntimeException('Rolled back to release ' . $target . ', but these steps failed: ' . implode('; ', $problems));
    }
    rawInfo('Rolled back to release ' . $target . '.');
});

before('deploy:setup', 'lameco:prepare_current');
// First after the switch: the release is live from here, even when a later step fails.
after('deploy:symlink', 'lameco:journal:published');
// Right after the switch, so lameco:hold:set waits no longer than needed.
after('deploy:symlink', 'lameco:hold:release');
after('deploy:symlink', 'lameco:remove_stub_release');

before('deploy', 'lameco:verify_deploy_branch');

// before() puts a hook in front of the earlier ones, so registering this first makes the hold check the last step
// before the switch, after database:migrate below and a project's own hooks.
before('deploy:symlink', 'lameco:hold:recheck');
before('deploy:symlink', 'lameco:build_assets');
after('lameco:build_assets', 'lameco:upload_assets');

// Restart right after the switch, before deploy:cleanup removes the previous release. Until the restart, php-fpm
// workers (realpath cache, opcache) and queue workers still resolve paths into the previous release and write to it
// (license.key, logs), so with one release kept on staging `rm -rf` of that release failed with "Directory not
// empty". A failed cleanup also skipped the restart, leaving the new release behind stale caches.
after('deploy:symlink', 'lameco:restart_php');
after('deploy:symlink', 'lameco:restart_supervisor');

before('crontab:sync', 'lameco:ensure_cron_lock_dir');
after('deploy:success', 'crontab:sync');
after('deploy:success', 'lameco:update_htpasswd');
after('deploy:success', 'lameco:warn_webroot_formie_uploads');

if (in_array(get('lameco_project_type'), ['symfony', 'kunstmaan'], true)) {
    before('deploy:symlink', 'database:migrate');
}

// Production hold and journal, for every project type.
after('deploy:lock', 'lameco:hold:check');
after('deploy:release', 'lameco:journal:begin');
// Registered after the other before('deploy:symlink') hooks, so it runs ahead of them and outside the publication
// mutex that lameco:hold:recheck takes.
before('deploy:symlink', 'lameco:migrations:detect');
after('deploy', 'lameco:journal:deploy');
after('deploy:failed', 'lameco:hold:release');
after('deploy:failed', 'lameco:hold:unlock_refused');
after('deploy:failed', 'lameco:journal:failed');
