<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\extractErrorSignatures;
use function Deployer\foldJournal;
use function Deployer\holdBlocksDeploy;
use function Deployer\parseDbState;
use function Deployer\parseLogBaseline;
use function Deployer\unknownDeployTasks;

final class HealthJournalTest extends TestCase
{
    private const array DB_STATE = [
        'migrations' => ['craft' => ['count' => 300, 'last' => 'm241001_000000_x']],
        'craft' => '5.0.0.20',
        'plugins' => ['formie' => '2.1.0'],
        'project_config' => 'abc',
    ];

    public function testDeployWithEqualDbStateAndOnlyAllowedTasksHasNoWrite(): void
    {
        $entry = $this->foldOne($this->deployEvents('7'));

        self::assertSame('none', $entry['write']);
        self::assertSame([], $entry['write_reasons']);
    }

    public function testChangedDbStateIsAWrite(): void
    {
        $after = self::DB_STATE;
        $after['migrations']['craft'] = ['count' => 301, 'last' => 'm241201_000000_y'];

        $entry = $this->foldOne($this->deployEvents('7', dbAfter: $after));

        self::assertSame('yes', $entry['write']);
        self::assertStringContainsString('migrations', implode(' ', $entry['write_reasons']));
    }

    public function testPluginSchemaVersionChangeIsAWrite(): void
    {
        $after = self::DB_STATE;
        $after['plugins']['formie'] = '2.2.0';

        self::assertSame('yes', $this->foldOne($this->deployEvents('7', dbAfter: $after))['write']);
    }

    public function testUnmeasuredDbStateIsAnUnknownWrite(): void
    {
        $entry = $this->foldOne($this->deployEvents('7', dbAfter: null));

        self::assertSame('unknown', $entry['write']);
    }

    public function testTaskOutsideTheAllowlistIsAnUnknownWrite(): void
    {
        $entry = $this->foldOne($this->deployEvents('7', unknownTasks: ['krt:practice_ids']));

        self::assertSame('unknown', $entry['write']);
        self::assertStringContainsString('krt:practice_ids', implode(' ', $entry['write_reasons']));
    }

    public function testDeployThatDidNotFinishIsAnUnknownWrite(): void
    {
        $events = array_slice($this->deployEvents('7'), 0, 3); // started, measured, published

        $entry = $this->foldOne($events);

        self::assertSame('published', $entry['status']);
        self::assertSame('unknown', $entry['write']);
    }

    public function testFailureMarksTheUnfinishedDeploy(): void
    {
        $events = array_slice($this->deployEvents('7'), 0, 2);
        $events[] = ['event' => 'deploy_failed', 'at' => 't'];

        $entry = $this->foldOne($events);

        self::assertSame('failed', $entry['status']);
        self::assertSame('unknown', $entry['write']);
    }

    public function testFailureDoesNotTouchAnEarlierFinishedDeploy(): void
    {
        $events = [...$this->deployEvents('6'), ['event' => 'deploy_failed', 'at' => 't']];

        self::assertSame('succeeded', $this->foldOne($events)['status']);
    }

    public function testRollbackBecomesItsOwnEntryAfterTheDeploy(): void
    {
        $events = [
            ...$this->deployEvents('6'),
            ...$this->deployEvents('7', previous: '6'),
            ['event' => 'rollback', 'from' => '7', 'to' => '6', 'at' => 't', 'problems' => []],
        ];

        $entries = foldJournal($events);

        self::assertCount(3, $entries);
        self::assertSame('rollback', $entries[2]['type']);
        self::assertSame('6', $entries[2]['to']);
    }

    public function testHoldBlocksOnlyANormalDeploy(): void
    {
        self::assertFalse(holdBlocksDeploy(false, '', false));
        self::assertTrue(holdBlocksDeploy(true, '', false));
        self::assertTrue(holdBlocksDeploy(true, 'weekly', false));
        self::assertFalse(holdBlocksDeploy(true, 'security', false));
        self::assertFalse(holdBlocksDeploy(true, 'revert', false));
        self::assertFalse(holdBlocksDeploy(true, '', true));
    }

    public function testUnknownDeployTasksHonoursExactNamesAndWildcards(): void
    {
        self::assertSame(
            ['krt:practice_ids', 'database:migrate'],
            unknownDeployTasks(
                ['deploy:info', 'craft:clear-caches/all', 'krt:practice_ids', 'database:migrate', 'deploy:info'],
                ['deploy:info', 'craft:clear-caches/*'],
            ),
        );
    }

    public function testDbStateParsesMariadbBatchOutput(): void
    {
        $output = implode("\n", [
            "migration\tcraft\t300\tm241001_000000_x",
            "migration\tplugin:formie\t12\tm240101_000000_f",
            "craft\t5.0.0.20",
            "plugin\tformie\t2.1.0",
            "plugin\tseomatic\t3.0.12",
            "projectconfig\tabc",
        ]);

        self::assertSame([
            'migrations' => [
                'craft' => ['count' => 300, 'last' => 'm241001_000000_x'],
                'plugin:formie' => ['count' => 12, 'last' => 'm240101_000000_f'],
            ],
            'craft' => '5.0.0.20',
            'plugins' => ['formie' => '2.1.0', 'seomatic' => '3.0.12'],
            'project_config' => 'abc',
        ], parseDbState($output));
    }

    public function testDbStateWithoutCraftInfoIsUnmeasured(): void
    {
        self::assertNull(parseDbState("ERROR 1146 (42S02): Table 'db.info' doesn't exist"));
    }

    public function testErrorSignaturesUseExceptionClassAndReleaseIndependentLocation(): void
    {
        $log = implode("\n", [
            '2026-12-09 13:55:22 [web.ERROR] [yii\base\ErrorException:1] yii\base\ErrorException: Maximum execution time of 30 seconds exceeded in /home/site/releases/41/vendor/composer/ClassLoader.php:429',
            '2026-12-09 13:56:22 [web.ERROR] [yii\base\ErrorException:1] yii\base\ErrorException: Maximum execution time of 30 seconds exceeded in /home/site/releases/42/vendor/composer/ClassLoader.php:429',
            '2026-12-09 13:57:00 [web.INFO] [application] Request handled in /home/site/releases/42/web/index.php:12',
            '[09-Dec-2026 13:55:22 Europe/Amsterdam] PHP Fatal error:  Uncaught TypeError: x() in /home/site/releases/42/modules/Foo.php on line 7',
            '2026-12-09 13:58:00 [web.ERROR] [yii\web\HttpException:404] yii\web\NotFoundHttpException: Template not found in /home/site/releases/42/vendor/craftcms/cms/src/web/Controller.php:12',
            '2026-12-09 13:59:00 [queue.ERROR] [craft\db\Connection::open] SQLSTATE[HY000] [2002] Connection refused',
        ]);

        self::assertSame([
            'TypeError @ releases/*/modules/Foo.php:7',
            'craft\db\Connection::open',
            'yii\base\ErrorException @ releases/*/vendor/composer/ClassLoader.php:429',
        ], extractErrorSignatures($log));
    }

    public function testLogBaselineRecordsOffsetAndSignaturesPerFile(): void
    {
        $output = "@@lameco-log 120 /s/storage/logs/web-2026-12-09.log\n"
            . "2026-12-09 13:59:00 [web.ERROR] [TypeError] TypeError: x in /s/releases/4/a.php:3\n"
            . "@@lameco-log 0 /s/storage/logs/phperrors.log\n";

        self::assertSame([
            '/s/storage/logs/web-2026-12-09.log' => ['offset' => 120, 'signatures' => ['TypeError @ releases/*/a.php:3']],
            '/s/storage/logs/phperrors.log' => ['offset' => 0, 'signatures' => []],
        ], parseLogBaseline($output));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deployEvents(
        string $release,
        ?string $previous = null,
        ?array $dbAfter = self::DB_STATE,
        array $unknownTasks = [],
        bool $security = false,
    ): array {
        return [
            [
                'event' => 'deploy_started',
                'release' => $release,
                'previous_release' => $previous,
                'sha' => 'sha' . $release,
                'security' => $security,
                'db_before' => self::DB_STATE,
                'unknown_tasks' => $unknownTasks,
                'at' => 't',
            ],
            ['event' => 'deploy_measured', 'release' => $release, 'db_after' => $dbAfter, 'at' => 't'],
            ['event' => 'deploy_published', 'release' => $release, 'at' => 't'],
            ['event' => 'deploy_finished', 'release' => $release, 'at' => 't'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function foldOne(array $events): array
    {
        $entries = foldJournal($events);
        $deploys = array_values(array_filter($entries, fn (array $e): bool => $e['type'] === 'deploy'));

        return $deploys[count($deploys) - 1];
    }
}
