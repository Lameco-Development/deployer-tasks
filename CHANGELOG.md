# Changelog

## [2.5.2](https://github.com/Lameco-Development/deployer-tasks/compare/2.5.1...2.5.2) (2026-12-02)


### Bug Fixes

* deel web/formie-uploads alleen zolang de project config ernaar verwijst ([a661e58](https://github.com/Lameco-Development/deployer-tasks/commit/a661e5869ad923bec38dc7ee49ea3d5fd3dbbbf4))
* deel web/formie-uploads alleen zolang de project config ernaar verwijst ([4933d39](https://github.com/Lameco-Development/deployer-tasks/commit/4933d3977964c000e4456fa4af0e4876f9ef5dc2))
* waarschuw voor formie-uploads in de webroot alleen bij Craft-projecten ([40bde43](https://github.com/Lameco-Development/deployer-tasks/commit/40bde432ccf1e7233192c41c7be61d79fda06065))

## [2.5.1](https://github.com/Lameco-Development/deployer-tasks/compare/2.5.0...2.5.1) (2026-11-18)


### Bug Fixes

* herstart php-fpm en supervisor voor het opruimen van releases ([#79](https://github.com/Lameco-Development/deployer-tasks/issues/79)) ([6e09904](https://github.com/Lameco-Development/deployer-tasks/commit/6e0990414f0f748e69441970a475eafc8f394fc6))

## [2.5.0](https://github.com/Lameco-Development/deployer-tasks/compare/2.4.0...2.5.0) (2026-11-18)


### Features

* eerste deploy na lameco:deactivate loopt niet meer vast ([#76](https://github.com/Lameco-Development/deployer-tasks/issues/76)) ([194f93d](https://github.com/Lameco-Development/deployer-tasks/commit/194f93d086f46eecddafd6cebef725001e7c6b9a))

## [2.4.0](https://github.com/Lameco-Development/deployer-tasks/compare/2.3.0...2.4.0) (2026-09-25)


### Features

* resolve build_assets' package manager from the packageManager pin ([4f85cec](https://github.com/Lameco-Development/deployer-tasks/commit/4f85ceca57bf9a9c15241505767a83cd53df712f))
* stop handmatige deploys vanaf een verouderde of vuile branch ([#72](https://github.com/Lameco-Development/deployer-tasks/issues/72)) ([a9c8211](https://github.com/Lameco-Development/deployer-tasks/commit/a9c821196d8cdaa49221026d836b769cc4859bac))

## [2.3.0](https://github.com/Lameco-Development/deployer-tasks/compare/2.2.0...2.3.0) (2026-09-11)


### Features

* implement flock for cron jobs and ensure lock directory exists ([f7ba4f1](https://github.com/Lameco-Development/deployer-tasks/commit/f7ba4f189998043f6c163839ce51e41d3f97df2f))

## [2.2.0](https://github.com/Lameco-Development/deployer-tasks/compare/2.1.0...2.2.0) (2026-06-11)


### Features

* add local endpoint support to lameco:sync ([ef91d38](https://github.com/Lameco-Development/deployer-tasks/commit/ef91d3814beb5a665d70a2594f7d72db9f92ded1))
* default lameco:sync to production -&gt; staging selection ([f0f23db](https://github.com/Lameco-Development/deployer-tasks/commit/f0f23db41cc696f3ff92155c0ccfa5e29499e1c0))
* order lameco:sync endpoints as local, staging, then production ([6369035](https://github.com/Lameco-Development/deployer-tasks/commit/6369035e1b2ba47f3102431c0819f94588198a64))

## [2.1.0](https://github.com/Lameco-Development/deployer-tasks/compare/2.0.0...2.1.0) (2026-06-08)


### Features

* support Deployer 8 alongside Deployer 7 ([#63](https://github.com/Lameco-Development/deployer-tasks/issues/63)) ([4d996c8](https://github.com/Lameco-Development/deployer-tasks/commit/4d996c81ae04d86d94e08f3084f4704686c0e41b))

## [2.0.0](https://github.com/Lameco-Development/deployer-tasks/compare/1.4.1...2.0.0) (2026-05-22)


### ⚠ BREAKING CHANGES

* The lameco:db_download, lameco:db_upload, lameco:sync, and lameco:deactivate tasks now invoke the mariadb and mariadb-dump clients instead of mysql and mysqldump. Every host that runs these tasks — locally and on each remote — must have the MariaDB client installed; the task will otherwise fail with "command not found".

### Features

* switch database CLI from mysql/mysqldump to mariadb/mariadb-dump ([60c965a](https://github.com/Lameco-Development/deployer-tasks/commit/60c965a37233cb6d9b78156471f3401dd5f704b6))

## [1.4.1](https://github.com/Lameco-Development/deployer-tasks/compare/1.4.0...1.4.1) (2026-05-11)


### Miscellaneous Chores

* add release-please automation ([d494fa1](https://github.com/Lameco-Development/deployer-tasks/commit/d494fa148e1d9b51c0f7d869793fde6fc57ec450))
* add release-please automation ([c67a474](https://github.com/Lameco-Development/deployer-tasks/commit/c67a4747963caff1bcf255106d7038269d6dc003))
