<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\dbProbeFailure;
use function Deployer\foldJournal;
use function Deployer\holdBlocksDeploy;
use function Deployer\isSecurityBoundary;
use function Deployer\parseDbState;
use function Deployer\unknownDeployTasks;

final class HealthJournalTest extends TestCase
{
    private const array DB_STATE = [
        'migrations' => ['craft' => ['count' => 300, 'last' => 'm241001_000000_x']],
        'craft' => '5.0.0.20',
        'plugins' => ['formie' => '2.1.0'],
        'project_config' => 'abc',
        'identity' => 'db-a',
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
        $events[] = ['event' => 'deploy_failed', 'release' => '7', 'at' => 't'];

        $entry = $this->foldOne($events);

        self::assertSame('failed', $entry['status']);
        self::assertSame('unknown', $entry['write']);
    }

    public function testFailureWithoutAReleaseDoesNotMarkAnotherDeploy(): void
    {
        // A deploy that failed before its snapshot (git, lock) has no release yet and wrote nothing. Its failure
        // hook must not mark the deploy that is still running next to it.
        $events = array_slice($this->deployEvents('7'), 0, 3);
        $events[] = ['event' => 'deploy_failed', 'release' => null, 'at' => 't'];

        self::assertSame('published', $this->foldOne($events)['status']);
    }

    public function testPublicationWithoutASnapshotIsAnUnknownWrite(): void
    {
        $events = [...$this->deployEvents('6'), ['event' => 'deploy_published', 'release' => '7', 'at' => 't', 'unbound' => true]];

        $entry = $this->foldOne($events);

        self::assertSame('7', $entry['release']);
        self::assertSame('unknown', $entry['write']);
    }

    public function testSecurityBoundaryIsIndependentOfTheLane(): void
    {
        self::assertTrue(isSecurityBoundary('security', ''));
        // A route-W release that carries a new security fix: still held by the hold, but a boundary.
        self::assertTrue(isSecurityBoundary('weekly', '1'));
        self::assertTrue(isSecurityBoundary('', 'true'));
        self::assertFalse(isSecurityBoundary('weekly', ''));
        self::assertFalse(isSecurityBoundary('revert', '0'));
        self::assertTrue(holdBlocksDeploy(true, 'weekly', false));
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
            "identity\t" . str_repeat('a', 64),
            "migration\tcraft\t300\tm241001_000000_x",
            "migration\tplugin:formie\t12\tm240101_000000_f",
            "craft\t5.0.0.20",
            "plugin\tformie\t2.1.0",
            "plugin\tseomatic\t3.0.12",
            "projectconfig\tabc",
            "content\t120\t400\t2026-12-09 10:00:00",
        ]);

        self::assertSame([
            'migrations' => [
                'craft' => ['count' => 300, 'last' => 'm241001_000000_x'],
                'plugin:formie' => ['count' => 12, 'last' => 'm240101_000000_f'],
            ],
            'craft' => '5.0.0.20',
            'plugins' => ['formie' => '2.1.0', 'seomatic' => '3.0.12'],
            'project_config' => 'abc',
            'content' => ['count' => 120, 'max_id' => 400, 'updated' => '2026-12-09 10:00:00'],
            'identity' => str_repeat('a', 64),
        ], parseDbState($output));
    }

    public function testADeployThatSwitchesTheDatabaseIsAWriteEvenWithEqualMeasurements(): void
    {
        $after = self::DB_STATE;
        $after['identity'] = 'db-b';

        $entry = $this->foldOne($this->deployEvents('7', dbAfter: $after));

        self::assertSame('yes', $entry['write']);
        self::assertStringContainsString('connection', implode(' ', $entry['write_reasons']));
    }

    public function testAHealthVerdictMarksOnlyItsOwnRelease(): void
    {
        $entries = foldJournal([
            ...$this->deployEvents('6'),
            ...$this->deployEvents('7', previous: '6'),
            ['event' => 'deploy_healthy', 'release' => '6', 'at' => 't'],
        ]);

        self::assertTrue($entries[0]['healthy']);
        self::assertFalse($entries[1]['healthy']);
    }

    public function testEmptyElementsTableStillYieldsAContentWatermark(): void
    {
        // The probe prints `content<TAB>0<TAB><TAB>` for an empty table: the trailing empty columns are values.
        $state = parseDbState("craft\t5.0.0.20\nprojectconfig\tabc\ncontent\t0\t\t\n");

        self::assertSame(['count' => 0, 'max_id' => null, 'updated' => null], $state['content'] ?? null);
    }

    public function testDeployWithoutAPublicationEventIsAnUnknownWrite(): void
    {
        $events = $this->deployEvents('7');
        unset($events[2]); // deploy_published lost (journal I/O failed right after the switch)

        $entry = $this->foldOne(array_values($events));

        self::assertSame('unknown', $entry['write']);
        self::assertStringContainsString('published', implode('; ', $entry['write_reasons']));
    }

    public function testDbStateWithoutCraftInfoIsUnmeasured(): void
    {
        self::assertNull(parseDbState("ERROR 1146 (42S02): Table 'db.info' doesn't exist"));
    }

    public function testProbeFailureIsUnmeasuredWithItsReason(): void
    {
        $output = "unmeasured\tconnection failed (code 2002)";

        self::assertNull(parseDbState($output));
        self::assertSame('connection failed (code 2002)', dbProbeFailure($output));
        self::assertNull(dbProbeFailure("craft\t5.0.0.20"));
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
