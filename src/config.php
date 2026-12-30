<?php

namespace Deployer;

require_once __DIR__ . '/functions.php';

// Deployer

set('deploy_path', '~');

set('lameco_keep_releases_staging', 1);
set('lameco_keep_releases_default', 3);
set('keep_releases', fn () => isStaging()
    ? get('lameco_keep_releases_staging')
    : get('lameco_keep_releases_default'));

$sharedDirs = get('shared_dirs');
set('shared_dirs', function () use ($sharedDirs) {
    $dirs = $sharedDirs;
    $projectType = get('lameco_project_type');
    if (in_array($projectType, ['kunstmaan', 'craftcms'], true)) {
        $dirs[] = '{{lameco_public_dir}}/uploads';
    }
    if ($projectType === 'craftcms') {
        $dirs[] = 'translations';
    }
    return array_unique($dirs);
});

$sharedFiles = get('shared_files');
set('shared_files', function () use ($sharedFiles) {
    $files = $sharedFiles;
    $projectType = get('lameco_project_type');
    if (in_array($projectType, ['symfony', 'kunstmaan'], true)) {
        $files[] = '.env';
    }
    return array_unique($files);
});

// Without its own TMPDIR, Composer shares /tmp with every project on the server: cweagans/composer-patches writes to a
// fixed path there, which belongs to the first project that deploys. Set on `bin/composer` and not in `env`: Deployer 7
// also exports `env` in runLocally(), and a hook would be skipped by --start-from and invoke().
set('lameco_project_tmpdir', true);

(static function (): void {
    if (! Deployer::get()->config->has('bin/composer')) {
        return;
    }

    // The recipe's own `bin/composer`, unresolved. Everything else it refers to comes from the host it is bound to below.
    $recipeComposer = clone Deployer::get()->config;
    foreach (array_diff($recipeComposer->keys(), ['bin/composer']) as $key) {
        unset($recipeComposer[$key]);
    }

    set('bin/composer', function () use ($recipeComposer) {
        $hostComposer = clone $recipeComposer;
        $hostComposer->bind(currentHost()->config());
        $composer = $hostComposer->get('bin/composer');
        if (! get('lameco_project_tmpdir')) {
            return $composer;
        }

        // Resolved on the host: `~` in deploy_path does not expand inside quotes. The cron lock files live here too,
        // so never empty it.
        $directory = run('mkdir -p {{deploy_path}}/tmp && cd {{deploy_path}}/tmp && pwd');
        if (! str_starts_with($directory, '/')) {
            throw new \RuntimeException('No absolute path for {{deploy_path}}/tmp: "' . $directory . '".');
        }

        return isset(get('env', [])['TMPDIR'])
            ? $composer
            : 'env TMPDIR=' . escapeshellarg($directory) . ' ' . $composer;
    });
})();

set('crontab:jobs', function () {
    $jobs = [];

    if (composerHasPackage('putyourlightson/craft-blitz')) {
        $jobs[] = getCronMinute() . ' * * * * /usr/bin/flock -n {{deploy_path}}/tmp/blitz-cache-refresh-expired.lock {{bin/php}} {{current_path}}/craft blitz/cache/refresh-expired';
    }

    if (composerHasPackage('verbb/formie')) {
        $jobs[] = getCronMinute() . ' * * * * /usr/bin/flock -n {{deploy_path}}/tmp/formie-prune-data-retention-submissions.lock {{bin/php}} {{current_path}}/craft formie/gc/prune-data-retention-submissions';
    }

    return $jobs;
});

// Detect project type based on key files.
if (file_exists('bin/console') && file_exists('src/Kernel.php')) {
    if (composerHasPackage('kunstmaan/admin-bundle')) {
        $projectType = 'kunstmaan';
    } else {
        $projectType = 'symfony';
    }

    $dumpDir = 'var';
    $publicDir = 'public';
} elseif (file_exists('craft')) {
    $projectType = 'craftcms';
    $dumpDir = 'storage';
    $publicDir = 'web';
} elseif (file_exists('artisan')) {
    $projectType = 'laravel';
    $dumpDir = 'storage';
    $publicDir = 'public';
} else {
    throw new \RuntimeException('Unknown project type: cannot determine from current directory.');
}

set('lameco_project_type', $projectType);
set('lameco_dump_dir', $dumpDir);
set('lameco_public_dir', $publicDir);

set('lameco_download_dirs', function () {
    $dirs = [];
    $projectType = get('lameco_project_type');
    if (in_array($projectType, ['kunstmaan', 'craftcms'], true)) {
        $dirs[] = '{{lameco_public_dir}}/uploads';
    }
    if ($projectType === 'craftcms') {
        $dirs[] = 'translations';
    }
    return array_unique($dirs);
});

set('lameco_upload_dirs', function () {
    $dirs = [];
    $projectType = get('lameco_project_type');
    if (in_array($projectType, ['kunstmaan', 'craftcms'], true)) {
        $dirs[] = '{{lameco_public_dir}}/uploads';
    }
    if ($projectType === 'craftcms') {
        $dirs[] = 'translations';
    }
    return array_unique($dirs);
});

set('lameco_assets_dirs', ['{{lameco_public_dir}}/dist']);
set('lameco_assets_files', []);
set('lameco_assets_build_flags', '');

// Directory under releases/ that lameco:prepare_current points {{current_path}} at before the first deploy after
// lameco:deactivate. lameco:remove_stub_release removes it once a real release is live.
set('lameco_stub_release', 'stub');

set('lameco_restart_supervisor', true);
set('lameco_supervisor_configs', ['{{http_user}}.conf']);

set('lameco_restart_php', true);
set('lameco_php_config', 'php-fpm-{{http_user}}.service');
