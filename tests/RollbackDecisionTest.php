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

    /**
     * @param list<array<string, mixed>> $events
     * @param list<string> $onDisk
     * @return array{allowed: bool, reason: string, target: ?string}
     */
    private function decide(
        array $events,
        string $active = '7',
        string $rollbackFrom = '7',
        array $onDisk = ['6', '7'],
        ?array $currentDb = self::DB_STATE,
    ): array {
        return rollbackDecision(foldJournal($events), $active, $rollbackFrom, $onDisk, $currentDb);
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
    ): array {
        return [
            [
                'event' => 'deploy_started',
                'release' => $release,
                'previous_release' => $previous,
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
}
