<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\foldJournal;
use function Deployer\rollbackDecision;

final class RollbackDecisionTest extends TestCase
{
    private const array DB_STATE = [
        'migrations' => ['craft' => ['count' => 300, 'last' => 'm241001_000000_x']],
        'craft' => '5.0.0.20',
        'plugins' => [],
        'project_config' => 'abc',
        'content' => ['count' => 120, 'max_id' => 400, 'updated' => '2026-12-09 10:00:00'],
        'identity' => 'db-a',
    ];

    private const array DB_STATE_MIGRATED = [
        'migrations' => ['craft' => ['count' => 301, 'last' => 'm241201_000000_y']],
        'craft' => '5.0.0.21',
        'plugins' => [],
        'project_config' => 'abc',
        'content' => ['count' => 120, 'max_id' => 400, 'updated' => '2026-12-09 10:00:00'],
        'identity' => 'db-a',
    ];

    public function testWriteFreeDeployRollsBackToThePreviousJournaledRelease(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')]);

        self::assertTrue($decision['allowed'], $decision['reason']);
        self::assertSame('6', $decision['target']);
    }

    public function testMissingRollbackFromIsRefused(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], rollbackFrom: '');

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('rollback_from', $decision['reason']);
    }

    public function testRefusesWhenTheBadReleaseIsNoLongerActive(): void
    {
        // A newer deploy (8) went live after the workflow judged 7.
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('7', '6'), ...$this->deploy('8', '7')],
            active: '8',
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('not active', $decision['reason']);
    }

    public function testRefusesASecondRollbackAfterARollback(): void
    {
        $events = [
            ...$this->deploy('6'),
            ...$this->deploy('7', '6'),
            ['event' => 'rollback', 'from' => '7', 'to' => '6', 'at' => 't', 'problems' => []],
        ];

        $decision = $this->decide($events, active: '6', rollbackFrom: '6');

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesAfterAWrite(): void
    {
        $after = self::DB_STATE;
        $after['project_config'] = 'def';

        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6', dbAfter: $after)], currentDb: $after);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('write', $decision['reason']);
    }

    public function testRefusesAfterAnUnknownWrite(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6', unknownTasks: ['app:seed'])]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('app:seed', $decision['reason']);
    }

    public function testRefusesWhenTheDbChangedSincePublication(): void
    {
        $now = self::DB_STATE;
        $now['migrations']['craft']['count'] = 301;

        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], currentDb: $now);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('since', $decision['reason']);
    }

    public function testRefusesWhenTheDbCannotBeMeasuredNow(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], currentDb: null);

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesWhenThePreviousReleaseWasNotJournaled(): void
    {
        // The first deploy after the journal was switched on: release 6 predates it.
        $decision = $this->decide($this->deploy('7', '6'));

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('journal', $decision['reason']);
    }

    public function testRefusesWhenThePreviousReleaseNeverFinished(): void
    {
        $events = [...array_slice($this->deploy('6'), 0, 3), ...$this->deploy('7', '6')];

        self::assertFalse($this->decide($events)['allowed']);
    }

    public function testRefusesAReleaseThatWasRolledBackBefore(): void
    {
        $events = [
            ...$this->deploy('5'),
            ...$this->deploy('6', '5'),
            ['event' => 'rollback', 'from' => '6', 'to' => '5', 'at' => 't', 'problems' => []],
            // A manual symlink back to 6, then a deploy on top of it.
            ...$this->deploy('7', '6'),
        ];

        self::assertFalse($this->decide($events)['allowed']);
    }

    public function testRefusesWhenTheTargetDirectoryIsGone(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], onDisk: ['7']);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('releases/6', $decision['reason']);
    }

    public function testRefusesToRemoveASecurityRelease(): void
    {
        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6', security: true)]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('security', $decision['reason']);
    }

    public function testRefusesATargetOlderThanAnInterveningSecurityRelease(): void
    {
        // 7 carried a security fix; 8 replaced it and the journal still names 7 as previous, but suppose the
        // journal's previous release points further back (manual symlink to 6 before deploying 8).
        $events = [...$this->deploy('6'), ...$this->deploy('7', '6', security: true), ...$this->deploy('8', '6')];

        $decision = $this->decide($events, active: '8', rollbackFrom: '8', onDisk: ['6', '7', '8']);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('security', $decision['reason']);
    }

    public function testAllowsRollingBackOntoTheSecurityReleaseItself(): void
    {
        $events = [...$this->deploy('6'), ...$this->deploy('7', '6', security: true), ...$this->deploy('8', '7')];

        $decision = $this->decide($events, active: '8', rollbackFrom: '8', onDisk: ['6', '7', '8']);

        self::assertTrue($decision['allowed'], $decision['reason']);
        self::assertSame('7', $decision['target']);
    }

    public function testRefusesWhenAFailedMigrationAttemptLiesBetweenTargetAndBadRelease(): void
    {
        // Release 1 runs on schema A. Release 2 migrates to schema B and fails before the switch, so release 1
        // keeps serving on schema B. Release 3 starts and ends on B without writing. Old code of release 1 has
        // never been proven against schema B, so 3 -> 1 must be refused.
        $events = [
            ...$this->deploy('1'),
            ...array_slice($this->deploy('2', '1', dbAfter: self::DB_STATE_MIGRATED), 0, 2),
            ['event' => 'deploy_failed', 'release' => '2', 'at' => 't'],
            ...$this->deploy('3', '1', dbBefore: self::DB_STATE_MIGRATED, dbAfter: self::DB_STATE_MIGRATED),
        ];

        $decision = $this->decide(
            $events,
            active: '3',
            rollbackFrom: '3',
            onDisk: ['1', '2', '3'],
            currentDb: self::DB_STATE_MIGRATED,
        );

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesWhenTheDbChangedBetweenTheTargetDeployAndTheBadDeploy(): void
    {
        // A manual `craft migrate` over SSH after release 6 went live: the bad deploy starts on another schema.
        $events = [
            ...$this->deploy('6'),
            ...$this->deploy('7', '6', dbBefore: self::DB_STATE_MIGRATED, dbAfter: self::DB_STATE_MIGRATED),
        ];

        $decision = $this->decide($events, currentDb: self::DB_STATE_MIGRATED);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 6', $decision['reason']);
    }

    public function testRefusesWhenTheTargetDbStateWasNotMeasured(): void
    {
        $decision = $this->decide([...$this->deploy('6', dbAfter: null), ...$this->deploy('7', '6')]);

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesWhenAnAttemptBetweenTargetAndBadReleaseHadAnUnknownWrite(): void
    {
        // Release 7 ran a project hook outside the allowlist; it was rolled back by hand with `dep rollback`,
        // so 8 names 6 as previous release. Whatever 7's hook wrote is still in the database.
        $events = [
            ...$this->deploy('6'),
            ...$this->deploy('7', '6', unknownTasks: ['app:seed']),
            ...$this->deploy('8', '6'),
        ];

        $decision = $this->decide($events, active: '8', rollbackFrom: '8', onDisk: ['6', '7', '8']);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('app:seed', $decision['reason']);
    }

    public function testRefusesWhenContentChangedSincePublication(): void
    {
        // Editors, cron or the queue of the bad release saved elements after the switch.
        $now = self::DB_STATE;
        $now['content'] = ['count' => 121, 'max_id' => 401, 'updated' => '2026-12-09 10:03:00'];

        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], currentDb: $now);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('content', $decision['reason']);
    }

    public function testRefusesWhenContentWasNotMeasured(): void
    {
        $now = self::DB_STATE;
        $now['content'] = null;

        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6')], currentDb: $now);

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesWhenTheTargetDeployFailedAfterPublication(): void
    {
        $events = [
            ...array_slice($this->deploy('6'), 0, 3),
            ['event' => 'deploy_failed', 'release' => '6', 'at' => 't'],
            ...$this->deploy('7', '6'),
        ];

        self::assertFalse($this->decide($events)['allowed']);
    }

    public function testRefusesWhenTheBadReleaseWasPublishedWithoutAJournalSnapshot(): void
    {
        // `dep deploy --start-from deploy:symlink` or a failed snapshot: only the publication is known.
        $events = [
            ...$this->deploy('6'),
            ['event' => 'deploy_published', 'release' => '7', 'at' => 't', 'unbound' => true],
        ];

        self::assertFalse($this->decide($events)['allowed']);
    }

    public function testRefusesWhenTheBadReleaseHasNoPublicationEvent(): void
    {
        $bad = $this->deploy('7', '6');
        unset($bad[2]);

        $decision = $this->decide([...$this->deploy('6'), ...array_values($bad)]);

        self::assertFalse($decision['allowed']);
    }

    public function testRefusesWhenTheTargetHasNoPublicationEvent(): void
    {
        $target = $this->deploy('6');
        unset($target[2]);

        $decision = $this->decide([...array_values($target), ...$this->deploy('7', '6')]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('published', $decision['reason']);
    }

    public function testRefusesWhenAReleaseOnDiskBetweenTargetAndBadHasNoJournaledAttempt(): void
    {
        // Release 7 was created by a run the journal never saw (journal off, snapshot failed); it may have migrated.
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('8', '6')],
            active: '8',
            rollbackFrom: '8',
            onDisk: ['6', '7', '8'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 7', $decision['reason']);
    }

    public function testRefusesWhenTheReleasesLogShowsAnUnjournaledAttemptInBetween(): void
    {
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('8', '6')],
            active: '8',
            rollbackFrom: '8',
            onDisk: ['6', '8'],
            logged: ['5', '6', '7', '8'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 7', $decision['reason']);
    }

    public function testOlderReleasesWithoutJournalEntriesDoNotBlock(): void
    {
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('7', '6')],
            onDisk: ['4', '5', '6', '7'],
            logged: ['3', '4', '5', '6', '7'],
        );

        self::assertTrue($decision['allowed'], $decision['reason']);
    }

    public function testNamedReleasesAreOrderedByTheReleasesLog(): void
    {
        $decision = $this->decide(
            [...$this->deploy('alpha'), ...$this->deploy('gamma', 'alpha')],
            active: 'gamma',
            rollbackFrom: 'gamma',
            onDisk: ['alpha', 'gamma'],
            logged: ['alpha', 'beta', 'gamma'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release beta', $decision['reason']);
    }

    public function testRefusesWhenTheDeployMovedToAnotherDatabaseWithEqualMeasurements(): void
    {
        // Release 7 points at another database whose Craft tables measure the same as release 6's.
        $other = self::DB_STATE;
        $other['identity'] = 'db-b';

        $decision = $this->decide([...$this->deploy('6'), ...$this->deploy('7', '6', dbAfter: $other)], currentDb: $other);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('connection', $decision['reason']);
    }

    public function testRefusesWhenTheTargetRanOnAnotherDatabase(): void
    {
        $other = self::DB_STATE;
        $other['identity'] = 'db-b';

        $decision = $this->decide([...$this->deploy('6', dbAfter: $other, dbBefore: $other), ...$this->deploy('7', '6')]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('connection', $decision['reason']);
    }

    public function testRefusesWhenTheDbIdentityIsMissing(): void
    {
        // A measurement from before the identity was recorded.
        $old = self::DB_STATE;
        unset($old['identity']);

        $decision = $this->decide([...$this->deploy('6', dbAfter: $old, dbBefore: $old), ...$this->deploy('7', '6')]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('identity', $decision['reason']);
    }

    public function testRefusesATargetThatWasNeverJournaledAsHealthy(): void
    {
        $decision = $this->decide([...$this->deploy('6', healthy: false), ...$this->deploy('7', '6')]);

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('healthy', $decision['reason']);
    }

    public function testAHealthVerdictForAnotherReleaseDoesNotCount(): void
    {
        $events = [
            ...$this->deploy('6', healthy: false),
            ...$this->deploy('7', '6', healthy: false),
            ['event' => 'deploy_healthy', 'release' => '7', 'at' => 't'],
        ];

        self::assertFalse($this->decide($events)['allowed']);
    }

    public function testCustomNumericReleaseNamesAreOrderedByTheReleasesLog(): void
    {
        // release_name set by the project: 80, 81, 9. Release 81 was never journaled and lies between 80 and 9.
        $decision = $this->decide(
            [...$this->deploy('80'), ...$this->deploy('9', '80')],
            active: '9',
            rollbackFrom: '9',
            onDisk: ['80', '81', '9'],
            logged: ['80', '81', '9'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 81', $decision['reason']);
    }

    public function testRefusesAReleaseOnDiskThatTheReleasesLogDoesNotKnow(): void
    {
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('7', '6')],
            onDisk: ['6', '7', '5'],
            logged: ['6', '7'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 5', $decision['reason']);
    }

    public function testRefusesWhenAnUnjournaledReleaseStartedAfterTheBadRelease(): void
    {
        // Release 8 started after 7 (journal off, snapshot failed) and stopped before its switch.
        $decision = $this->decide(
            [...$this->deploy('6'), ...$this->deploy('7', '6')],
            onDisk: ['6', '7', '8'],
            logged: ['6', '7', '8'],
        );

        self::assertFalse($decision['allowed']);
        self::assertStringContainsString('release 8', $decision['reason']);
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param list<string> $onDisk
     * @param list<string> $logged
     * @return array{allowed: bool, reason: string, target: ?string}
     */
    private function decide(
        array $events,
        string $active = '7',
        string $rollbackFrom = '7',
        array $onDisk = ['6', '7'],
        ?array $currentDb = self::DB_STATE,
        array $logged = [],
    ): array {
        return rollbackDecision(foldJournal($events), $active, $rollbackFrom, $onDisk, $currentDb, $logged);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deploy(
        string $release,
        ?string $previous = null,
        ?array $dbAfter = self::DB_STATE,
        array $unknownTasks = [],
        bool $security = false,
        ?array $dbBefore = self::DB_STATE,
        bool $healthy = true,
    ): array {
        $events = [
            [
                'event' => 'deploy_started',
                'release' => $release,
                'previous_release' => $previous,
                'security' => $security,
                'db_before' => $dbBefore,
                'unknown_tasks' => $unknownTasks,
                'at' => 't',
            ],
            ['event' => 'deploy_measured', 'release' => $release, 'db_after' => $dbAfter, 'at' => 't'],
            ['event' => 'deploy_published', 'release' => $release, 'at' => 't'],
            ['event' => 'deploy_finished', 'release' => $release, 'at' => 't'],
        ];
        if ($healthy) {
            $events[] = ['event' => 'deploy_healthy', 'release' => $release, 'at' => 't'];
        }

        return $events;
    }
}
