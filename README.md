# Deployer Tasks for Lameco

A collection of common tasks for [Deployer](https://deployer.org/) to streamline deployment workflows.

## Requirements

- PHP 8.4 or higher
- Deployer 7.0 or higher
- MariaDB client tools (`mariadb` and `mariadb-dump`) on every host that runs the database tasks (`lameco:db_download`, `lameco:db_upload`, `lameco:sync`, `lameco:deactivate`) — both locally and on each remote host. The legacy `mysql` / `mysqldump` binaries are no longer invoked; see [Upgrading from 1.x](#upgrading-from-1x).

## Installation

```bash
composer require lameco/deployer-tasks --dev
```

Or to migrate Capistrano to Deployer

```bash
php <(curl -s https://gist.githubusercontent.com/development-lameco/02e829e96ec8e7dd99657c5d65c2a09c/raw) .
```

## Available Tasks

### lameco:load

Loads project configuration for use in custom tasks.

- Detects project type (`symfony`, `kunstmaan`, `craftcms`, `laravel`) by checking for key files and composer packages.
- Sets `lameco_project_type`, `lameco_dump_dir`, and `lameco_public_dir` accordingly.
- These variables are used in default directory settings and can be overridden in your `deploy.php`.
- Adds shared directories per project type: `{{lameco_public_dir}}/uploads` for Kunstmaan and Craft CMS, plus `translations` for Craft CMS.
- Formie uploads are not shared from the webroot: Craft CMS projects keep them in `@storage/formie-uploads`, inside `storage`, which Deployer's `recipe/craftcms.php` already shares.

---

### lameco:verify_deploy_branch

Ensures the local branch matches the deployment branch.

- Compares the current local git branch with the branch configured on the host (or `-o branch=<name>` when provided).
- Stops the deployment if the branches do not match, preventing asset builds from mismatching the deployed code.
- If deploying to a `staging*` host without a branch configured, and `origin` has `release/*` branches, deployment is halted until a release branch is selected.
- Buiten CI (`GITHUB_ACTIONS` is niet `true`) moet de lokale branch na een `git fetch` gelijk zijn aan
  `origin/<branch>`, en mag de werkmap geen ongecommitte of untracked wijzigingen hebben (`git stash -u` helpt).
  Met `update_code_strategy = local_archive` gaat de lokale branch live en bouwt `lameco:build_assets` uit de
  lokale werkmap: zo gaat er nooit een verouderde of onafgemaakte versie mee. In CI zorgt de workflow zelf
  voor de juiste commit.
- Buiten CI stoppen `--branch`, `--tag` en `--revision` de deploy: die veranderen wat er geüpload wordt, maar niet
  wat er gecontroleerd wordt. Een andere branch deployen gaat met `-o branch=<naam>`. Een `git fetch` die mislukt
  stopt de deploy netjes, zonder de `deploy:failed`-hooks (zoals `deploy:unlock`) te draaien. Bij meerdere hosts
  loopt de controle host voor host.

---

### lameco:db_download

Downloads the remote database and imports it locally.

- Reads the remote `.env` file to extract DB credentials (supports Symfony, Craft CMS, Laravel formats, and `DATABASE_URL`).
- Creates a compressed database dump on the remote server.
- Downloads the dump to a local directory (as determined by `lameco_dump_dir`).
- Reads the local `.env` for local DB credentials.
- Drops and recreates the local database, then imports the dump.
- Cleans up dump files both remotely and locally.

---

### lameco:db_credentials

Displays remote database credentials.

- Reads the remote `.env` file.
- Extracts and prints the remote DB username and password.

---

### lameco:db_open

Opens the remote database of the selected host in [Sequel Ace](https://github.com/Sequel-Ace/Sequel-Ace), tunneled over SSH with your local SSH key.

- Reads the remote `.env` file and extracts DB user, password, name, host and port (supports Symfony `DATABASE_URL`, Craft `CRAFT_DB_*` and Laravel `DB_*`).
- Reads SSH host, port and user from the Deployer host config.
- Resolves the SSH key: uses the host's `identity_file` if set, otherwise falls back to the first existing of `~/.ssh/id_ed25519`, `~/.ssh/id_rsa`.
- Builds a `mysql://` URL with Sequel Ace's `ssh_*` query parameters and launches it via `open`. Sequel Ace then establishes the tunnel itself.
- macOS only. Errors out clearly on other platforms or when credentials/SSH key cannot be resolved.

**Example:**

```bash
dep lameco:db_open staging
dep lameco:db_open production
```

**Notes:**

- Sequel Ace must have sandbox access to the SSH key file — grant it in **Settings → Files**.
- Sequel Ace uses its own strict `ssh_known_hosts` file (under `~/Library/Containers/com.sequel-ace.sequel-ace/Data/.keys/`). On the first connection to a new host, the host key needs to be added — e.g. `ssh-keyscan -p 22 host.example.com >> ~/Library/Containers/com.sequel-ace.sequel-ace/Data/.keys/ssh_known_hosts_strict`.

---

### lameco:db_upload

Uploads a local database dump to a remote host and imports it.

- Looks for the dump file set in `dump_file` (automatically set by `lameco:db_download`).
- If `dump_file` is not set, auto-detects the most recently modified `current_*.sql.gz` in `lameco_dump_dir`.
- Uploads the dump to `{{deploy_path}}/shared` on the remote server.
- Reads the remote `.env` file to extract DB credentials.
- Drops and recreates the remote database, then imports the dump.
- Cleans up dump files both remotely and locally.

---

### lameco:download

Downloads directories from remote to local.

- Downloads each directory in `lameco_download_dirs` from `{{deploy_path}}/shared` on the remote to the same path locally.
- By default, downloads `['{{lameco_public_dir}}/uploads']`.
- For Craft CMS projects, also downloads the `translations` directory by default.

---

### lameco:upload

Uploads directories from local to remote.

- Uploads each directory in `lameco_upload_dirs` from local to `{{deploy_path}}/shared` on the remote.
- By default, uploads `['{{lameco_public_dir}}/uploads']`.
- For Craft CMS projects, also uploads the `translations` directory by default.

---

### lameco:sync

Syncs the database and/or uploaded files between two endpoints via SSH streaming.

- Prompts to select a sync scope: **Database and files**, **Database only**, or **Files only**.
- Interactively prompts for a source (data is copied **from**) and a destination (data is written **to**). Each can be any configured host or `local` (your own machine), in either direction — so you can pull a remote down to local, push local up to a remote, or sync one remote to another.
- The endpoint list is grouped for clarity: `local` first, then staging host(s), then production and any other host(s) — each group keeping its `deploy.php` declaration order.
- For safety the prompts default to the typical production → staging flow: the source defaults to the first non-staging (production-like) host and the destination defaults to the first staging host (detected via the `stage` label or `staging` in the host alias/hostname), even when multiple production hosts are configured.
- Requires confirmation before overwriting data on the destination.
- **Database sync**: streams the database directly between endpoints by piping `mariadb-dump | gzip` from the source to `gunzip | mariadb` on the destination — no temporary files are written to disk. Remote endpoints are reached over SSH; the `local` endpoint reads credentials from the project-root `.env` and runs directly.
- **File sync**: streams directories between endpoints by piping `tar` — no temporary files are written to disk. Local files live at the project root; remote files live under `{{deploy_path}}/shared`.
- Restarts PHP-FPM and Supervisor on the destination after the sync completes — skipped when the destination is `local`.
- Typical usage: sync production data to staging, or pull production data down to your local machine.

**Example:**

```bash
dep lameco:sync
```

The task will prompt to select the sync scope, source, and destination from `local` plus the configured hosts.

---

### lameco:build_assets

Builds local assets.

- Loads Node.js version from `.nvmrc` (its first line that is not empty or a `#` comment).
- Installs the correct Node.js version using nvm if not already installed.
- Loads nvm in a non-interactive bash shell and runs each command with `nvm use`, so manual `nvm use` is not required.
- Enables Corepack if supported by the Node.js version nvm resolved (Node 14.19+, 16.9+, or >16; aliases such as `lts/*` are resolved first). When that Node.js does not bundle Corepack (Node 25 and later), installs the version pinned in `lameco_corepack_version` into `~/.cache/lameco-corepack/<version>` (once) and puts it and its shims in front of `PATH` for this build only; the global Node install is left alone. Corepack 0.36.0 (the version the shared CI workflows pin) declares Node `^22.22.2 || ^24.15.0 || >=26.0.0`, so on Node 25 npm warns.
- Fails with a clear message when the package manager is not available.
- Runs right after `deploy:prepare` (so after `deploy:shared`), before `deploy:vendors` and any migrations, so a failed build leaves the database untouched. The upload (`lameco:upload_assets`) stays right before the switch, after the migrations and before `lameco:hold:recheck`, because a shared public dir such as `web/assets` is already live; when the hold check refuses the switch, that shared dir already holds the new assets.
- `dep deploy --start-from <step>` with a step after `deploy:prepare` skips the build but still uploads, so whatever the local build dir holds goes live: build locally first, or start from `deploy:prepare` or earlier.
- Installs dependencies and builds assets with the package manager from `packageManager` in `package.json` (yarn, pnpm or npm; yarn without a pin).
- Appends any flags set in `lameco_assets_build_flags` to the build command (after `--` for npm).

---

### lameco:upload_assets

Uploads built assets to remote.

- Uploads each directory in `lameco_assets_dirs` from local to `{{release_path}}` on the remote.
- Uploads each file in `lameco_assets_files` from local to `{{release_path}}` on the remote.
- Default: uploads `['{{lameco_public_dir}}/dist']` for directories, empty array for files.

---

### lameco:restart_php

Restarts php-fpm service.

- Restarts the service specified by `lameco_php_config` (default: `php-fpm-{{http_user}}.service`) on the remote server.
- Skips if `lameco_restart_php` is false.
- Draait direct na `deploy:symlink`, vóór `deploy:cleanup`. Tot de herstart lezen en schrijven de php-fpm-workers nog
  in de vorige release (realpath-cache, opcache). Met één bewaarde release op staging liep het opruimen van die
  release daardoor stuk op "Directory not empty".

---

### lameco:restart_supervisor

Restarts supervisor.

- Restarts each supervisor config in `lameco_supervisor_configs` using `supervisorctl`.
- Skips if `lameco_restart_supervisor` is false.
- Draait direct na `deploy:symlink`, vóór `deploy:cleanup`, om dezelfde reden als `lameco:restart_php`: de
  queue-workers draaien tot de herstart vanuit de vorige release.

---

### lameco:clear_manifest_cache

Clears the cached asset manifest of a Craft CMS release after the switch, with the caches rendered from it.

- Asks `craft clear-caches` which caches exist, so only installed and enabled plugins count. Then, in this order:
  1. `craft clear-caches/vite-file-cache` (craft-vite) and/or `craft clear-caches/twigpack-manifest-cache` (craft-twigpack).
  2. `craft invalidate-tags/template`: the template caches (`{% cache %}`). Sites keep the 404 page in one, and Blitz does not cache 404s.
  3. `craft blitz/cache/clear`, when Blitz is installed.
- Does nothing on non-Craft projects and on projects without either manifest cache.
- Skips with a warning when there is a manifest cache to clear but PHP-FPM is not restarted on the host (`lameco:restart_php` disabled or not selected for the host, `lameco_restart_php` false, or no `lameco_php_config`): workers of the previous release could fill the cache again. The check reads the configuration, not whether PHP-FPM really restarted in this run: with `--start-from`, or in a project that replaces the task with a reload, the clear still runs. A `craft queue/run` started by cron before the switch can also still be on the previous release.
- Runs after `deploy:symlink`, after `lameco:restart_php` and `lameco:restart_supervisor`, before `deploy:unlock`. The order of tasks hooked after `deploy:symlink` follows the order of registration: a project hook that reloads PHP-FPM or resets OPcache itself, registered in its `deploy.php`, runs after this task, not before it. Between the switch and the restart, a PHP-FPM worker of the previous release can cache that release's manifest under the key the new release reads (the manifest path through `current`); pages then reference asset files that no longer exist.
- It narrows that window, it does not close it: a request that read the stale manifest before the clear and ends after the Blitz clear still stores a stale page. The real fix is in the project, a cache key per release: `manifestPath` on `@root` instead of `@webroot`, or a release-specific `cacheKeySuffix` in `config/vite.php`.
- Cost per deploy: lock time, a few Craft console commands (the list, one clear per manifest cache, the template-cache invalidation and the Blitz clear), each with a timeout of 60 seconds. It empties little that was not empty already: the deploy clears Craft's data cache, and with it every `{% cache %}` fragment, right before `deploy:publish` (`craft:clear-caches/all` in Deployer's `craftcms` recipe, `craft:clear-caches/data` in the starter kit's `deploy.php`), and in the starter kit's layout Blitz stores its pages inside the release (`web/cache/blitz`), so a new release starts without any. Only where Blitz stores its pages outside the release, on a project whose deploy does not clear Blitz itself, does this task empty a filled page cache.
- The commands' output stays on the server, as in `lameco:rollback`: only the cache lines of the list (`- <id>  <label>`) come back to Deployer. A clear that Craft itself reports as failed while exiting 0 (`Error clearing cache …` on stderr) counts as failed.
- A clear counted as done is not proof that the entry is gone: the clears invalidate a cache tag, and a cache that cannot write the new tag value (a full disk, a `FileCache` directory the deploy user cannot write) only logs a warning in Craft's log. When pages still reference missing assets after a deploy, check that log.
- Never fails the deploy, because the release is already live. A failure is a warning that names the commands that failed and the ones that were done. When the list cannot be read (Craft does not boot, or the output is not the list), nothing is cleared. When a manifest clear fails, the template caches and Blitz are left alone: with a manifest that may still be stale they would only fill up with stale pages again. With a clean manifest the template caches and Blitz are each cleared and reported on their own.
- To turn it off, for example on a project that reads the manifest from `@root`, add to the project's `deploy.php`: `task('lameco:clear_manifest_cache')->disable();`

---

### crontab:sync

Synchronizes crontab jobs for the project.

- Automatically sets up crontab jobs based on project type and detected plugins (e.g., Craft CMS with Blitz or Formie).
- Jobs are defined in the `crontab:jobs` configuration, which is dynamically generated for Craft CMS projects.

---

### lameco:update_htpasswd

Updates .htpasswd file for staging environments.

- Automatically checks if the current hostname contains "staging".
- If it's a staging environment, creates or updates the `.htpasswd` file at `/projects/{{http_user}}/.local/nginx/.htpasswd`.
- Sets the username to `lameco` and uses the `http_user` value as the password, hashed with bcrypt.
- Uses `mkpasswd -m bcrypt` to generate the password hash as recommended by Rootnet.
- Skips the update if the `.htpasswd` file is already up-to-date.

---

### lameco:deactivate

Zet een staging-omgeving uit.

- Alleen op staging-hosts, en pas na bevestiging.
- Verwijdert de cronjobs, stopt Supervisor, wist de database (standaard ja) en de shared directories (standaard nee,
  `.env` blijft altijd staan), verwijdert `current`, `releases` en `.dep` en herstart PHP-FPM.
- Op `current` komt een gewone map met een placeholderpagina ("Staging niet actief").
- Weer aanzetten: eerst `dep lameco:sync` (productie naar staging, database en bestanden), daarna een deploy.

---

### lameco:prepare_current

Maakt `{{current_path}}` klaar voor de eerste deploy na `lameco:deactivate`.

- Draait vóór `deploy:setup`, en doet niets als `{{current_path}}` een symlink is, zoals na elke gewone deploy.
- Is `{{current_path}}` een gewone map met alleen de placeholder van `lameco:deactivate`, of een lege docroot, dan
  verhuist de inhoud naar de stub-release `releases/{{lameco_stub_release}}` en wordt `{{current_path}}` een symlink
  daarheen. Zonder deze stap stopt `deploy:setup` op die map. Weghalen helpt niet: het hostingpanel (Rootnet) maakt
  een ontbrekende docroot vanzelf opnieuw aan.
- Bezoekers zien de placeholder tot `deploy:symlink` naar de nieuwe release wisselt.
- Staat er iets anders in de map, dan blijft die staan en stopt `deploy:setup` zoals voorheen.

---

### lameco:remove_stub_release

Ruimt de stub-release van `lameco:prepare_current` op.

- Draait na `deploy:symlink` en verwijdert `releases/{{lameco_stub_release}}` zodra `{{current_path}}` naar een
  echte release wijst. Mislukt een deploy eerder, dan blijft de stub staan en ruimt de volgende deploy hem op.

---

### lameco:project_tmpdir

Sets `TMPDIR` to `{{deploy_path}}/tmp` for the remote commands from `deploy:vendors` on, and creates that directory.

- Projects that share a server share `/tmp`. cweagans/composer-patches 2 writes to a fixed path there, so `composer install` fails with "Permission denied" for every project but the first.
- A `TMPDIR` the project sets in `env` wins.
- To turn it off: `task('lameco:project_tmpdir')->disable();`

---

### Journal, rollback and production hold

Three small pieces for when a deploy turns out bad, the same for every project type (Craft CMS, Symfony, Kunstmaan, Laravel). None of them decides whether going back is safe: CI and the staging check come before `main`, and the human running a rollback decides.

**Journal.** Every `dep deploy` that created a release appends one JSON line to `{{deploy_path}}/.dep/journal`, at the end of the deploy or on failure:

```json
{"release":"42","sha":"3f2c…","at":"2026-12-09T05:12:03+01:00","lane":"","status":"success","published":true}
```

`published` is true once `deploy:symlink` ran, also when a later step failed; `status` is `failed` when the deploy failed anywhere. Journal I/O never fails or stalls a deploy: each journal command has a 15-second timeout, a journal path that is no regular file (a FIFO, a directory) is skipped, and when the line cannot be written the deploy prints a warning and goes on. `dep lameco:journal:last <host>` prints the last line (`null` when there is none); Deployer's task lines are printed too, so take the line that starts with `{` (`... | grep '^{'`). That is the line written last, not proof of what is live: deploys write after `deploy:unlock`, so an older one can write after a newer one, and a deploy killed after its switch writes none. Compare `release` and `sha` with `current` for that.

A deploy that fails before `deploy:symlink`, also one stopped by `lameco:hold:recheck`, marks its release `BAD_RELEASE` in the failure hooks (a warning when that fails, never a different deploy failure), so a rollback skips that code that never ran live. A deploy killed hard (SIGKILL, a CI timeout) runs no failure hooks and leaves its release unmarked.

**lameco:rollback.** Before you run it, establish which release was live and healthy before the bad one, from deployment evidence: its own journal line (`grep '"release":"<n>"' {{deploy_path}}/.dep/journal`, with `"published":true`), the deploy run that put it live, and the site working on it. `dep releases <host>` only helps to find release numbers: it shows when releases were made and which are marked, not which ran live, and a release from before this journal or from a deploy killed hard can sit unmarked in between. Then always name that release: `dep lameco:rollback <host> -o rollback_candidate=<release>`. `dep lameco:rollback <host>` takes the deploy lock, runs Deployer's own `rollback` (its own choice of the previous release, skipping releases marked `BAD_RELEASE`), and then, with restarts that respect `->disable()` and `->select()`, use `sudo -n` (never a password prompt) and, like the cache commands, print no output:

- Craft CMS: restarts PHP-FPM and supervisor first (`storage/` is shared, so no worker of the bad release refills a cleared cache), then `craft clear-caches/compiled-templates`, `clear-caches/data`, and `blitz/cache/clear` when Blitz is installed;
- Symfony and Kunstmaan: `bin/console cache:clear` first (`var/cache` belongs to each release, and PHP-FPM must not load the old container just before it is replaced), then the restarts;
- Laravel: the restarts first, as Craft, then `artisan view:clear` and `artisan cache:clear` (not `optimize:clear`: the config, route and event caches live in each release's own `bootstrap/cache`, built for that release). `cache:clear` empties the whole cache store: sessions kept on that store log their users out.

Every step runs even when an earlier one fails, also when Deployer switched `current` and then failed to mark the bad release; the task then exits non-zero and names the failed steps. It prints a warning first: a rollback only restores code. Hooks a project hung on Deployer's `rollback` task do not run: this task does its own aftercare in its own order.

Do **not** use it when the deploy being undone:

- ran database migrations (a new plugin or package version, a content migration);
- changed Craft project config (`project.yaml`), or installed or removed a plugin.

The old code then runs against a database it does not know. Use a revert PR and a new deploy (`-o lane=revert`) instead, with a database restore when the migrations cannot stay.

**Production hold.** `dep lameco:hold:set <host> -o hold_reason="..."` (the reason is printed in deploy output, so keep it short and free of sensitive details) writes `{{deploy_path}}/shared/.dep/production-hold` (written aside and moved into place); `dep lameco:hold:clear <host>` removes it. While it exists, `lameco:hold:check` (right after `deploy:lock`) stops a normal deploy, and `lameco:hold:recheck` (the last step before `deploy:symlink`) stops a deploy for which the hold was set halfway: that release is not published, the attempt is journaled as failed and the deploy lock is released. Without a hold file both checks are a single `test -e`; the hold is the file's existence, and a reason that cannot be read only shows as empty. A hold set in the moment between the recheck and the switch does not stop that deploy, only the next one. These deploys pass the hold, which stays set:

- `-o lane=security`: a security update;
- `-o lane=revert`: the revert of the rejected release;
- `-o override_hold=1`: a fix forward that a human approved.

A rollback ignores the hold and leaves it in place.

**Not covered.** Deployer's `deploy:lock` tests for the lock file and then writes it, so two runs that start at the same moment can both get past it; Deployer also releases the lock before `deploy:cleanup`. Do not start a rollback while a deploy runs.

---

## Parameters

- `lameco_project_type`: Project type (auto-detected: `symfony`, `kunstmaan`, `craftcms`, `laravel`)
- `lameco_dump_dir`: Directory for database dumps (auto-set by project type)
- `lameco_public_dir`: Public directory (auto-set by project type)
- `lameco_download_dirs`: Directories to download from remote (default: `['{{lameco_public_dir}}/uploads']`, plus `translations` for Craft CMS)
- `lameco_upload_dirs`: Directories to upload to remote (default: `['{{lameco_public_dir}}/uploads']`, plus `translations` for Craft CMS)
- `lameco_assets_dirs`: Asset directories to upload (default: `['{{lameco_public_dir}}/dist']`)
- `lameco_assets_files`: Asset files to upload (default: `[]`)
- `lameco_assets_build_flags`: Extra flags to append to the yarn build command (default: `[]`)
- `lameco_corepack_version`: Corepack version installed when the build's Node.js does not bundle it (default: `0.36.0`, the version the shared CI workflows pin)
- `lameco_restart_php`: Enable/disable PHP-FPM restart (default: true)
- `lameco_php_config`: PHP-FPM systemd service name (default: `php-fpm-{{http_user}}.service`)
- `lameco_restart_supervisor`: Enable/disable supervisor restart (default: true)
- `lameco_supervisor_configs`: Supervisor config files (default: `[get('http_user') . '.conf']`)
- `lameco_stub_release`: Map onder `releases/` voor de stub-release van `lameco:prepare_current` (standaard: `stub`)
- `http_user`: User running PHP-FPM or supervisor

## Task Dependencies

- `lameco:load` runs before `deploy`
- `lameco:verify_deploy_branch` runs before `deploy`
- `lameco:prepare_current` runs before `deploy:setup`
- `lameco:remove_stub_release` runs after `deploy:symlink`
- `lameco:project_tmpdir` runs before `deploy:vendors`
- `lameco:db_download`, `lameco:db_credentials`, `lameco:download`, and `lameco:upload` depend on `lameco:load`
- `lameco:build_assets` runs after `deploy:prepare` (after `deploy:shared`), before `deploy:vendors` and the migrations
- `lameco:upload_assets` runs before `deploy:symlink`, after the migrations, before `lameco:hold:recheck`
- `lameco:restart_php` and `lameco:restart_supervisor` run after `deploy:symlink`, before `deploy:cleanup`
- `lameco:clear_manifest_cache` runs after `deploy:symlink`, after the restarts and before `deploy:unlock`
- `crontab:sync` and `lameco:update_htpasswd` run after `deploy:success`
- `lameco:hold:check` runs after `deploy:lock`, `lameco:hold:recheck` last before `deploy:symlink`, and `lameco:hold:unlock_refused` after `deploy:failed`
- `lameco:mark_unpublished_bad` runs first after `deploy:failed`
- `lameco:journal:begin` runs after `deploy:release`, `lameco:journal:published` first after `deploy:symlink`, `lameco:journal:deploy` after `deploy` and `lameco:journal:failed` after `deploy:failed`

## Usage

Include the tasks in your `deploy.php` file:

```php
require 'vendor/lameco/deployer-tasks/src/tasks.php';

// Override or extend parameters if needed
set('lameco_assets_dirs', ['public/build']);
add('lameco_supervisor_configs', ['app.conf', 'queue.conf']);
set('lameco_php_config', 'php-fpm-customuser.service');
```

## Notes

- Project type detection is automatic and supports Symfony, Kunstmaan, Craft CMS, and Laravel.
- Database credential extraction supports `.env` formats for Symfony (`DATABASE_URL`), Craft CMS (`CRAFT_DB_*`), and Laravel (`DB_*`).
- Asset build and upload tasks expect a working Node.js/yarn setup and `.nvmrc` file.
- `lameco:build_assets` expects nvm in `$NVM_DIR` (or `~/.nvm`) and uses `bash -lc` to load it.
- Supervisor and PHP-FPM restarts are configurable and can be disabled per project.
- For staging hosts, configure a deployment branch (or pass `-o branch=<name>`) if `release/*` branches exist to avoid ambiguous deployments.

## Upgrading from 1.x

Version 2.0 switches all database CLI invocations from `mysql` / `mysqldump` to `mariadb` / `mariadb-dump`. This is a breaking change: the affected tasks (`lameco:db_download`, `lameco:db_upload`, `lameco:sync`, `lameco:deactivate`) will fail with `command not found` on any host where only the legacy MySQL client is installed.

To upgrade:

1. Install the MariaDB client package locally and on every remote host that runs the database tasks.
   - On Debian/Ubuntu: `apt install mariadb-client`.
   - On macOS via Homebrew: `brew install mariadb`.
2. If you cannot install the MariaDB client on a given host, create symlinks as a stopgap:
   ```bash
   ln -s "$(command -v mysql)"     /usr/local/bin/mariadb
   ln -s "$(command -v mysqldump)" /usr/local/bin/mariadb-dump
   ```
3. The `MYSQL_PWD` environment variable is still used for password handling — the MariaDB client honors it for backward compatibility, so no credential changes are required.
4. The `lameco:db_open` task still builds a `mysql://` URL for Sequel Ace; that is a Sequel Ace URL scheme and is unaffected.

## Contributing

### Commit messages

This repository uses [Conventional Commits](https://www.conventionalcommits.org/). Release tags, GitHub Releases and `CHANGELOG.md` are produced automatically by [release-please](https://github.com/googleapis/release-please) based on commit prefixes:

| Prefix | Effect on next release |
|---|---|
| `feat:` | Minor bump (e.g. `1.4.0` → `1.5.0`), listed under **Features** in the changelog |
| `fix:` | Patch bump (e.g. `1.4.0` → `1.4.1`), listed under **Bug Fixes** |
| `feat!:` or any commit with a `BREAKING CHANGE:` footer | Major bump (e.g. `1.4.0` → `2.0.0`) |
| `docs:`, `chore:`, `refactor:`, `style:`, `test:`, `ci:`, `build:` | No version bump, no changelog entry |

Example: `feat: add lameco:db_open task to open remote DB in Sequel Ace via SSH tunnel`

When release-please detects a releasable commit on `main`, it opens (or updates) a **"chore: release X.Y.Z"** PR. Merging that PR creates the git tag and a GitHub Release; Packagist auto-discovers the tag.

## License

This package is open-sourced software licensed under the MIT license.
