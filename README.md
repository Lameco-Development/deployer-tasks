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
- For Craft CMS, `{{lameco_public_dir}}/formie-uploads` is shared only while `config/project/project.yaml` still contains `@webroot/formie-uploads`. Projects that moved Formie uploads to `@storage/formie-uploads` keep them in `storage`, which Deployer's `recipe/craftcms.php` already shares. Only the literal string `@webroot/formie-uploads` is recognised: a path set through an environment variable, or a `@webroot` filesystem with `formie-uploads` as its subpath, is not, and then `{{lameco_public_dir}}/formie-uploads` is no longer shared.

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

- Loads Node.js version from `.nvmrc`.
- Installs the correct Node.js version using nvm if not already installed.
- Loads nvm in a non-interactive bash shell and runs each command with `nvm use`, so manual `nvm use` is not required.
- Enables Corepack if supported by Node.js version (Node 14.19+, 16.9+, or >16).
- Installs dependencies with yarn.
- Builds assets with yarn.
- Appends any flags set in `lameco_assets_build_flags` to the yarn build command.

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

### lameco:warn_webroot_formie_uploads

Warns that a Craft CMS project still stores Formie uploads in the webroot.

- Runs once after `deploy:success`, also with several hosts.
- Prints a warning only for a Craft CMS project that requires `verbb/formie` and whose `config/project/project.yaml` still contains `@webroot/formie-uploads` (see `lameco:load` for the shared directory that goes with it).

---

### Journal, rollback and production hold

Three small pieces for when a deploy turns out bad: a journal of deploys, a manual `lameco:rollback` that only switches code back when that is safe, and a production hold that stops normal deploys while someone looks. They work the same for every project type (Craft CMS, Symfony, Kunstmaan, Laravel).

**Journal.** Every `dep deploy` appends one JSON line to `{{deploy_path}}/.dep/journal`, after the deploy or on failure:

```json
{"event":"deploy","release":"42","sha":"3f2c…","at":"2026-12-09T05:12:03+01:00","lane":"","security":false,"migrations":"no","status":"success","published":true}
```

`migrations` is decided statically by `lameco:migrations:detect`, right before `deploy:symlink` (after composer install, while `current` still points at the live release). It compares the migration files of the new release with those of the live release on the host, by relative path; it reads file names only, so no task runs differently, no database is touched and no project output is read or stored. Only the `*.php` files directly in these directories count:

- Craft CMS: `migrations/` (content migrations), and Craft's and plugins' `vendor/*/*/src/migrations/`, `vendor/*/*/migrations/` and `vendor/*/*/packages/*/src/migrations/` (a plugin in a monorepo package, such as Freeform);
- Symfony and Kunstmaan: `migrations/`, `src/Migrations/` and `app/DoctrineMigrations/` (older layouts), and bundles' `vendor/*/*/migrations/` and `vendor/*/*/src/Migrations/`;
- Laravel: `database/migrations/`, and packages' `vendor/*/*/database/migrations/` and `vendor/*/*/migrations/`.

The value is:

- `yes`: the new release contains a migration file the live release did not have (a newly installed plugin with its install migration included);
- `no`: it contains none (files that were removed do not count: they cannot run);
- `unknown`: the comparison could not run (the first deploy, without a live release; a migration directory that cannot be read; the command failed), the deploy stopped before the comparison (a failed migration step included), or the deploy runs a task with "migrat" in its name that is not the recipe's own step (`craft:migrate/all`, `craft:migrate/up`, `craft:up`, `database:migrate`, `artisan:migrate`): such a project task may read migrations from a directory not listed above. The exception is a short list of project tasks known to touch no database, now only `formie_uploads:migrate`. That task moves Formie uploads on disk, and older code may expect them in the old place: a rollback across the deploy that ran it is not refused, so check the uploads location before rolling back across it.

The trade-off is fail-closed: a new migration file counts as `yes` even when it turns out to be a no-op or had already been applied by hand. What it does not see: data written by deploy hooks outside migrations (for example a project's own `after('database:migrate', …)` task that rehashes secrets or fills a search index), `craft project-config/apply` changes, and migrations run by hand outside `dep deploy` (`dep craft:migrate/all` writes no journal line).

`published` is true once `deploy:symlink` ran, also when a later step failed; `status` is `failed` when the deploy failed anywhere. `security` is true for `-o lane=security` and for `-o security_boundary=1` (a normal release that carries a security fix and must still be stopped by the hold). A rollback appends a line too (`"event":"rollback"`, from, to, failed steps). Writes go through a lock file (`.dep/journal.lock`, created with the shell's noclobber so exactly one run gets it, also where `mkdir` is not atomic, as with uutils coreutils on Ubuntu 26.04), and journal I/O never fails a deploy: a missing line only makes a later rollback across that release refuse. `dep lameco:journal:last <host>` prints the last line; Deployer's task lines are printed too, so take the line that starts with `{` (`... | grep '^{'`).

**lameco:rollback.** `dep lameco:rollback <host>` takes the deploy lock (and stops, leaving the lock alone, when another run holds it) and the publication lock (see the hold below; it waits up to 30 seconds for a deploy that is publishing). It picks the newest release before the current one in Deployer's `.dep/releases_log` that was live according to the journal (`published`, or a rollback went to it), still exists and is not marked `BAD_RELEASE`, or takes `-o rollback_to=<release>`, and runs Deployer's `rollback` with that release, without prompting. Deployer's own `rollback_candidate` is not used: it takes the newest older release directory, also one whose deploy stopped before the switch and never ran against the database. The rollback refuses, with exit code 1 and the reason, in these cases:

1. a deploy after the target (the one being rolled back, or a later attempt that stopped before its switch) brought migrations, or whether it did is unknown: `migrations` is `yes` or `unknown`, or its journal line is missing;
2. the target is older than a security deploy (`security: true`);
3. the target was never live: no journal line shows it published, so a release from before the journal existed is no target either.

It also stops when the target is not an older release than the current one in `.dep/releases_log`, is marked `BAD_RELEASE`, or no longer exists (`deploy:cleanup` keeps `keep_releases` releases: 3 on production, 1 on staging). On staging, with `keep_releases` 1, there is never a target to roll back to, by design: a rollback there always stops, and a bad staging deploy is fixed with a new deploy.

After the switch it frees the publication lock and restarts PHP-FPM and supervisor (`lameco:restart_php`, `lameco:restart_supervisor`) first, so no worker of the bad release refills a cache, then clears caches per project type:

- Craft CMS: compiled templates and data caches (`craft clear-caches/compiled-templates`, `clear-caches/data`) and the Blitz cache when Blitz is installed;
- Symfony and Kunstmaan: `bin/console cache:clear` (environment from the shared `.env`, as the recipe);
- Laravel: `artisan view:clear` and `artisan cache:clear`, the caches in the shared `storage/` that the bad release wrote. Not `optimize:clear`: the config, route and event caches live in each release's own `bootstrap/cache`, built for that release when it was deployed, and `optimize:clear` would leave the old release without them;

and runs `crontab:sync` with its hooks (a project's own cron jobs included), each only when its host selection (`->select()`) matches the host, as in a deploy. Once the switch is confirmed, every step runs even when an earlier one fails; the task then exits non-zero and names the failed steps with their exit code only. On every way out, refused or failed, it removes its deploy lock and its publication lock. The hold does not stop a rollback, and a rollback leaves the hold in place.

What it does **not** do:

- no database rollback. A deploy that migrated goes back with a revert PR and a new deploy (`-o lane=revert`), and a database restore when the migrations cannot stay;
- nothing automatic. A human runs `lameco:rollback`, for example after the deploy workflow set the hold and reported an unhealthy deploy;
- no check of what the bad release wrote through web requests, cron or the queue since it went live, of data written by deploy hooks outside migrations, of project config changes, or of migrations run by hand: see `migrations` above.

**Production hold.** `dep lameco:hold:set <host> -o hold_reason="..."` writes `{{deploy_path}}/shared/.dep/production-hold`; `dep lameco:hold:clear <host>` removes it. Both take the publication lock (`shared/.dep/production-hold.lock`) and replace the file atomically. While the hold exists, `lameco:hold:check` (right after `deploy:lock`, before a release is created) stops a normal deploy and releases the deploy lock, and `lameco:hold:recheck` (right before `deploy:symlink`) stops a deploy for which the hold was set halfway: that release is not published and the attempt is journaled as failed. `lameco:hold:recheck` takes the publication lock and keeps it through `deploy:symlink` (`lameco:hold:release` frees it right after the switch, or on failure), so a hold is either seen by that check or set after the switch; `lameco:hold:set` waits up to 30 seconds for it. A lock older than five minutes is left over from a killed run and is taken over, by one run only.

`before()` puts a hook in front of the hooks registered earlier, so a project's own `before('deploy:symlink', …)` hook, registered after requiring `tasks.php`, runs before `lameco:migrations:detect` and `lameco:hold:recheck`, outside the publication lock; nothing runs between `lameco:hold:recheck` and `deploy:symlink`. Only a hook registered before requiring `tasks.php` runs after the recheck, while the lock is held: when it takes longer than 30 seconds, a `lameco:hold:set` or `lameco:rollback` at that moment fails with exit code 75.

A deploy refused by `lameco:hold:recheck` fails, so Deployer runs the `deploy:failed` hooks; the deploy lock is released by the project's own `deploy:unlock` hook when it has one, and otherwise by `lameco:hold:unlock_refused`. These deploys pass the hold, which stays set:

- `-o lane=security`: a security update;
- `-o lane=revert`: the revert of the rejected release;
- `-o override_hold=1`: a fix forward that a human approved.

**Defaults.** Journal and hold are on for every project type. Existing `deploy.php` files need no change on Deployer 7 or 8: the hold does nothing until a hold file exists, the journal adds one line per deploy and never fails it, and the migration detection only reads file names. Turn the journal off with `set('lameco_journal', false)`; every rollback is then refused.

**Not covered.** Deployer's `deploy:lock` is not atomic (it tests for the lock file, then writes it), so a deploy and a rollback can both get past it. The rollback narrows this with the publication lock, which is atomic: no deploy publishes while the rollback reads its evidence and switches, and a deploy that already created its release has no journal line yet, so the rollback refuses across it. What remains: a deploy that got past `deploy:lock` in that moment but creates its release only after the rollback switched publishes over the rollback (its code fits the database it migrated). Deployer also releases its lock in `deploy:unlock`, before `deploy:cleanup` and the success hooks, so a deploy or rollback that starts in that window overlaps with the end of the previous deploy. That cleanup can remove an old release a rollback picked; the rollback checks that its target exists before the switch, not after it. A `GracefulShutdownException` in `lameco:hold:check` releases the deploy lock on its own host only; with several hosts, the others keep theirs.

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
- `lameco_restart_php`: Enable/disable PHP-FPM restart (default: true)
- `lameco_php_config`: PHP-FPM systemd service name (default: `php-fpm-{{http_user}}.service`)
- `lameco_restart_supervisor`: Enable/disable supervisor restart (default: true)
- `lameco_supervisor_configs`: Supervisor config files (default: `[get('http_user') . '.conf']`)
- `lameco_stub_release`: Map onder `releases/` voor de stub-release van `lameco:prepare_current` (standaard: `stub`)
- `lameco_journal`: Keep the deploy journal that `lameco:rollback` decides from (default: true)
- `http_user`: User running PHP-FPM or supervisor

## Task Dependencies

- `lameco:load` runs before `deploy`
- `lameco:verify_deploy_branch` runs before `deploy`
- `lameco:prepare_current` runs before `deploy:setup`
- `lameco:remove_stub_release` runs after `deploy:symlink`
- `lameco:db_download`, `lameco:db_credentials`, `lameco:download`, and `lameco:upload` depend on `lameco:load`
- `lameco:build_assets` runs before `deploy:symlink`
- `lameco:upload_assets` runs after `lameco:build_assets`
- `lameco:restart_php` and `lameco:restart_supervisor` run after `deploy:symlink`, before `deploy:cleanup`
- `crontab:sync` and `lameco:update_htpasswd` run after `deploy:success`
- `lameco:hold:check` runs after `deploy:lock`, `lameco:hold:recheck` last before `deploy:symlink`, and `lameco:hold:release` right after `deploy:symlink` (and after `deploy:failed`)
- `lameco:journal:begin` runs after `deploy:release`, `lameco:migrations:detect` before `deploy:symlink` (ahead of the other hooks there), `lameco:journal:published` first after `deploy:symlink`, `lameco:journal:deploy` after `deploy` and `lameco:journal:failed` after `deploy:failed`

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
