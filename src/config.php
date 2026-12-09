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
        // Only while the project still stores Formie uploads in the webroot. Once its filesystem points at
        // @storage/formie-uploads, sharing web/formie-uploads would keep the old public directory alive.
        if (usesWebrootFormieUploads()) {
            $dirs[] = '{{lameco_public_dir}}/formie-uploads';
        }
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

// Health journal, rollback and production hold. The journal is on for Craft projects only: its DB state query reads
// Craft's own tables. Turn it off per project with set('lameco_health_journal', false).
set('lameco_health_journal', fn () => get('lameco_project_type') === 'craftcms');
set('lameco_journal_log_files', [
    '{{deploy_path}}/shared/storage/logs/web-*.log',
    '{{deploy_path}}/shared/storage/logs/queue-*.log',
    '{{deploy_path}}/shared/storage/logs/phperrors.log',
]);
// Absolute path of the pool's PHP-FPM error log on the host, when the deploy user can read it.
set('lameco_php_fpm_error_log', '');
// Deploy tasks that leave the database alone, or whose writes the DB state comparison measures (craft:migrate/all,
// craft:project-config/apply, and craft:up, which runs exactly those plus content migrations, see
// craftcms/cms src/console/controllers/UpController.php). Any other task in the deploy, such as a project's own
// hook, makes its write verdict "unknown". craft:gc is deliberately not here: it hard-deletes rows and runs every
// plugin's garbage collection handler (craftcms/cms src/services/Gc.php), none of which the comparison sees, so a
// deploy that runs it (the Craft recipe does) is never rolled back automatically. Add a project's own read-only
// tasks with add('lameco_journal_allowed_tasks', ['app:warm_cache']), only with proof that they do not write.
set('lameco_journal_allowed_tasks', [
    'deploy:info',
    'deploy:setup',
    'deploy:lock',
    'deploy:release',
    'deploy:update_code',
    'deploy:env',
    'deploy:shared',
    'deploy:writable',
    'deploy:vendors',
    'deploy:symlink',
    'deploy:unlock',
    'deploy:cleanup',
    'deploy:success',
    'craft:clear-caches/*',
    'craft:migrate/all',
    'craft:project-config/apply',
    'craft:up',
    'crontab:sync',
    'lameco:verify_deploy_branch',
    'lameco:prepare_current',
    'lameco:remove_stub_release',
    'lameco:build_assets',
    'lameco:upload_assets',
    'lameco:restart_php',
    'lameco:restart_supervisor',
    'lameco:ensure_cron_lock_dir',
    'lameco:update_htpasswd',
    'lameco:warn_webroot_formie_uploads',
    'lameco:hold:check',
    'lameco:hold:recheck',
    'lameco:hold:release',
    'lameco:hold:unlock_refused',
    'lameco:journal:*',
]);
