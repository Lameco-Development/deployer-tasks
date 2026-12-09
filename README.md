# Deployer Tasks for Lameco

A collection of common tasks for [Deployer](https://deployer.org/) to streamline deployment workflows.

## Requirements

- PHP 8.4 or higher
- Deployer 7.0 or higher
- MariaDB client tools (`mariadb` and `mariadb-dump`) on every host that runs the database tasks (`lameco:db_download`, `lameco:db_upload`, `lameco:sync`, `lameco:deactivate`) — both locally and on each remote host. The legacy `mysql` / `mysqldump` binaries are no longer invoked; see [Upgrading from 1.x](#upgrading-from-1x).
- For the health journal on Craft CMS hosts: `{{bin/php}}` on the host (PHP 7.4 or later) with the PDO driver of the site's database, which Craft needs anyway.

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

### Health journal, rollback and production hold

These tasks give the deploy workflow what it needs to judge a deploy and, when it is safe, to put the previous release back without git. Automatic rollback is meant for route W (weekly updates) only; route S and route-W releases with a security fix are never rolled back.

**Health journal.** On Craft CMS projects every `dep deploy` appends JSON events to `{{deploy_path}}/.dep/journal`:

- after `deploy:update_code`, under the deploy lock (`lameco:journal:snapshot`): release, previous release, git revision, `composer.lock` hash, `lane`, security boundary, user, the log baseline and the DB state before migrations;
- as the last step before `deploy:symlink` but one (`lameco:journal:measure`): the DB state again, after `craft:migrate/all`, `craft:project-config/apply` and every other hook before the switch;
- right after `deploy:symlink` (`lameco:journal:published`), after the whole deploy (`lameco:journal:finished`) and on failure (`lameco:journal:failed`);
- after a passing health check, when the deploy workflow runs `dep lameco:journal:healthy <host> -o release=<release>` for the release that check judged (`deploy_healthy`). This task fails loudly when it cannot record the verdict.

Every event names the release that the snapshot read under the lock, so a deploy that overlaps after `deploy:unlock` cannot sign off another deploy's release. Appends and rotation (the journal is kept at 1,000 to 2,000 events, rotated in the snapshot) share a lock directory, `.dep/journal.lock`, so the finished event of the previous deploy cannot be lost to the next deploy's rotation. A run only removes a lock directory it still owns (an owner token in it), and taking over a stale one happens under a second lock (`journal.lock.takeover`) that checks the age again, so two runs that both find the same stale lock cannot both get in.

The DB state and the log baseline are measured on the host by a small PHP script (`src/host-probe.php`, run with `{{bin/php}}`, uploaded to `.dep/` once per version): the database credentials and log lines never pass through Deployer. The script prints only validated fields (printable ASCII, numbers, a hash) or a fixed failure code, and exception messages are never passed on. When the release has a `config/db.php`, that file and the release's `vendor/autoload.php` are evaluated in a child PHP process whose stdout and stderr go to `/dev/null`, so nothing they print reaches Deployer, also not through `fwrite(STDOUT, …)` or `fwrite(STDERR, …)`, from shutdown functions or after a crash; the child returns only the resolved connection over a separate pipe, which the script validates. That needs `proc_open` on the host's PHP; without it the state of such a project stays unmeasured. The script uses the connection Craft itself would use: the release's `.env`, `config/db.php` when present (with the release's autoloader, so `App::env()` works), then the `CRAFT_DB_*` overrides (`CRAFT_DB_URL`, `CRAFT_DB_DSN`, `CRAFT_DB_UNIX_SOCKET`, server, port, table prefix normalised as Craft does), and Craft 3's `DB_*` names when nothing else is configured. It reads, in one read-only transaction with a 5-second connect timeout and a 10-second statement limit: migration count and last name per track, Craft's `schemaVersion`, the `schemaVersion` of every plugin, a SHA-256 of all `projectconfig` rows, and a content watermark over `elements` (count, highest id, latest `dateUpdated`). Every measurement carries a DB identity: a SHA-256 of driver, host, port, unix socket, database (the real path for SQLite), schema and table prefix, never the user or password. Two measurements with different or missing identities count as a difference, so equal tables in another database are not mistaken for the same database. The log baseline holds the byte size and the error signatures (exception class plus file:line; HTTP exceptions with a 4xx code, or a recognisable 4xx class when the code is missing, are left out; any other HTTP exception counts) of the two newest `storage/logs/web-*.log` and `queue-*.log`, `phperrors.log`, and the PHP-FPM error log when `lameco_php_fpm_error_log` is set; no log text.

Each deploy gets a write verdict:

- `yes`: the DB state differs after migrations and project config, including when the release reaches another database (another DB identity);
- `unknown`: the state could not be measured (the first deploy on a host has no live release to measure through), a task outside `lameco_journal_allowed_tasks` ran in the deploy, the deploy did not finish (aborted before or after the switch), the release went live without a snapshot (`--start-from`), or its publication was not journaled;
- `none`: none of the above.

Unknown counts as a write. `craft:gc` is not in the allowlist: it hard-deletes rows and runs every plugin's garbage collection handler, which the comparison does not see. A deploy that runs it, as the Craft recipe does, is therefore never rolled back automatically; a project that wants automatic rollback leaves `craft:gc` out of its `deploy` task (and runs it from cron). `craft:up` is allowed: it runs exactly the migrations and project config that the comparison measures.

What the journal does **not** see: rows that the bad release writes through web requests, cron or the queue outside `elements` (plugin tables, sessions, queue jobs), and element writes that leave count, highest id and latest `dateUpdated` unchanged. Element writes since publication are otherwise caught by the content watermark. Writes since publication can therefore not be fully excluded; whether `lameco:rollback` may run with that limit is an open owner decision, and until then it does (see *Not covered*).

Journal I/O never fails a deploy: a missing event only makes the verdict `unknown` and keeps a rollback closed. `dep lameco:journal:last <host>` prints the last entry (a deploy or a rollback) as one JSON line, including `write` and `write_reasons`; Deployer's task lines are printed too, so take the line that starts with `{` (`... | grep '^{'`). Only the last 300 events are read. The journal is on by default for Craft CMS and off for other project types; turn it off with `set('lameco_health_journal', false)`. Add a project's own read-only tasks with `add('lameco_journal_allowed_tasks', ['app:warm_cache'])`, only with proof that they do not write.

**lameco:rollback.** `dep lameco:rollback <host> -o rollback_from=<release>` takes the deploy lock (and stops, leaving it alone, when another run holds it) and refuses (exit code 1, with the reason) when:

- `rollback_from` is missing, or that release is no longer the active one;
- the last journal entry is not the deploy of that release (for example after an earlier rollback);
- that deploy had a write verdict of `yes` or `unknown`, the DB state or the content watermark changed since publication, or either cannot be measured now;
- the previous release has no finished and published deploy in the journal, has no `deploy_healthy` verdict (`lameco:journal:healthy`), was rolled back before, is marked `BAD_RELEASE` or no longer exists;
- a release created after the previous one (in `releases/` or in Deployer's `.dep/releases_log`) has no deploy attempt in the journal, also when it started after the bad release and stopped before its switch: a run the journal never saw may have migrated. Releases are ordered by their place in the releases log (a project's own numeric `release_name` need not ascend); only without a releases log by number. A release whose order is unknown (not in the log while there is one, or a name without a log) is refused as well;
- the DB state after the previous release's deploy differs from the state the bad deploy started on (a migration over SSH, a failed deploy attempt that migrated before it stopped, another database), or any deploy attempt in between had a write verdict other than `none`;
- the previous release is older than a journaled security boundary, including when the release being rolled back is itself one.

Otherwise it switches `current` to the previous release with Deployer's `rollback` (no prompt; the bad release gets `BAD_RELEASE`), restarts PHP-FPM and supervisor (`lameco:restart_php`, `lameco:restart_supervisor`) so no worker of the bad release refills a cache, clears Craft's compiled templates and data caches and, when installed, the Blitz cache, runs `crontab:sync` with its hooks (a project's own cron jobs included), journals the rollback and releases the lock. Once the switch is confirmed, every step runs even when Deployer's marking or an earlier step fails; the task then exits non-zero with the failures, named by exception class and exit code only (a command's output can hold whatever the project printed). The hold does not stop a rollback, and a rollback leaves the hold in place.

**Until the deploy workflow calls `lameco:journal:healthy`, every rollback is refused.** No release is known to be healthy without that verdict; this is fail-closed by design. The workflow side (L2b) records the verdict after a passing health check, for exactly the release it checked.

`deploy:cleanup` never removes the previous release of the deploy that just ran (`lameco:journal:protect`), so on staging (`keep_releases` 1) two releases remain on disk instead of one.

**Security boundary.** A deploy with `-o lane=security` (route S) or `-o security_boundary=1` is journaled as a security boundary (`security: true`); `lameco:rollback` never goes back past one. The workflow passes `-o security_boundary=1` for a route-W release that carries a new security fix: unlike `lane=security`, that option does not let the deploy pass the hold.

**Production hold.** `dep lameco:hold:set <host> -o hold_reason="..."` writes `{{deploy_path}}/shared/.dep/production-hold`; `dep lameco:hold:clear <host>` removes it. Both take the publication lock (`shared/.dep/production-hold.lock`) and replace the file atomically. While the hold exists, `lameco:hold:check` (right after `deploy:lock`, before a release is created) stops a normal deploy and releases the deploy lock, and `lameco:hold:recheck` (right before `deploy:symlink`) stops a deploy for which the hold was set halfway: that release is not published and the attempt is journaled as failed. `lameco:hold:recheck` takes the publication lock and keeps it through `deploy:symlink` (`lameco:hold:release` frees it right after the switch, or on failure), so a hold is either seen by that check or set after the switch; `lameco:hold:set` waits up to 30 seconds for it. A lock older than five minutes is left over from a killed run and is taken over, by one run only (see the journal lock above). A project's own `before('deploy:symlink', …)` hook, added in its `deploy.php` after this package, runs while the publication lock is held: when it takes longer than 30 seconds, a `lameco:hold:set` at that moment fails with exit code 75.

A deploy refused by `lameco:hold:recheck` fails, so Deployer runs the `deploy:failed` hooks. The deploy lock is released there, once: by the project's own `after('deploy:failed', 'deploy:unlock')` when it has one, otherwise by `lameco:hold:unlock_refused`. `lameco:hold:recheck` does not remove it itself, because another run could take the lock in between and the project's `deploy:unlock` would then remove that run's lock. These deploys pass and leave the hold in place:

- `-o lane=security`: a security update;
- `-o lane=revert`: the revert of the rejected release;
- `-o override_hold=1`: a fix forward that a human approved in the workflow.

`lameco:rollback`, `lameco:journal:last`, `lameco:journal:healthy` and the hold tasks themselves do not check the hold. The hold check works on every project, with or without the journal.

**Not covered.**

- Deployer releases its lock in `deploy:unlock`, before `deploy:cleanup` and the success hooks; a deploy that starts in that window overlaps with the end of the previous one. The journal binds its events to the release of its own snapshot and serialises its own writes, so the verdicts stay correct, but the overlap itself is Deployer's. Deployer's `deploy:lock` itself is not atomic (test, then write).
- The DB measurement follows `.env`, `config/db.php` and the `CRAFT_DB_*`/`DB_*` variables, but not a `db` component configured in `config/app.php` or `config/app.console.php`, and not a PostgreSQL `search_path` (`CRAFT_DB_SCHEMA`) that Craft sets when it connects. It does not boot Craft. Such a site is protected only when the measurement then fails (wrong or missing tables give `unknown`); if the probe reaches another database with Craft's tables, the comparison is about that database.
- **Owner decision pending: rollback with writes since publication not fully excluded.** `lameco:rollback` switches back when the measured DB state and the content watermark are unchanged, although writes outside `elements` (plugin tables, sessions, queue) cannot be seen. Whether rollback should be allowed at all under that limit is not decided; until it is, the current behaviour stays.
- A takeover lock (`….takeover`) left by a run killed in the milliseconds of its takeover is removed after five minutes; two runs that both remove such a guard at the same moment could still both take over the stale lock behind it.
- **Owner decision pending: `craft:gc` in the Craft recipe.** The recipe's `deploy` runs `craft:gc`, which is outside the allowlist, so on a project with the default recipe every deploy is `unknown` and `lameco:rollback` always refuses: only the hold and the notification remain. Automatic rollback works only on projects that take `craft:gc` out of their `deploy` (and run it from cron). Whether to do that across the sites is not decided.
- A `GracefulShutdownException` in `lameco:hold:check` releases the deploy lock on its own host only; with several hosts, the others keep theirs.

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
- `lameco_health_journal`: Keep the health journal (default: true for Craft CMS, false otherwise)
- `lameco_journal_log_files`: Log file patterns for the log baseline (default: `web-*.log`, `queue-*.log` and `phperrors.log` in `shared/storage/logs`)
- `lameco_php_fpm_error_log`: Absolute path of the PHP-FPM error log for the log baseline (default: empty, not recorded)
- `lameco_journal_allowed_tasks`: Deploy tasks that do not make the write verdict `unknown` (names or `fnmatch()` patterns)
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
- `lameco:hold:check` runs after `deploy:lock`, `lameco:hold:recheck` last before `deploy:symlink`, and `lameco:hold:release` first after `deploy:symlink` (and after `deploy:failed`)
- `lameco:journal:snapshot` runs after `deploy:update_code`, `lameco:journal:measure` before `deploy:symlink` (just before `lameco:hold:recheck`), `lameco:journal:published` right after `lameco:hold:release` after `deploy:symlink`, `lameco:journal:protect` before `deploy:cleanup`, `lameco:journal:finished` after `deploy` and `lameco:journal:failed` after `deploy:failed`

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
