<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\combineMigrations;
use function Deployer\holdBlocksDeploy;
use function Deployer\isSecurityBoundary;
use function Deployer\rollbackCandidates;
use function Deployer\rollbackRefusal;

final class RollbackRefusalTest extends TestCase
{
    public function testAllowsRollingBackADeployWithoutMigrations(): void
    {
        self::assertNull(rollbackRefusal([self::deploy('1'), self::deploy('2')], ['1', '2'], '2', '1'));
    }

    public function testRefusesWhenTheRolledBackDeployAppliedMigrations(): void
    {
        $refusal = rollbackRefusal([self::deploy('1'), self::deploy('2', migrations: 'yes')], ['1', '2'], '2', '1');

        self::assertStringContainsString('release 2 applied database migrations', (string) $refusal);
    }

    public function testRefusesWhenItIsUnknownWhetherTheDeployAppliedMigrations(): void
    {
        $refusal = rollbackRefusal([self::deploy('1'), self::deploy('2', migrations: 'unknown')], ['1', '2'], '2', '1');

        self::assertStringContainsString('unknown whether the deploy of release 2', (string) $refusal);
    }

    public function testRefusesWhenTheRolledBackDeployIsNotJournaled(): void
    {
        $refusal = rollbackRefusal([self::deploy('1')], ['1', '2'], '2', '1');

        self::assertStringContainsString('release 2 is not in the journal', (string) $refusal);
    }

    public function testRefusesWhenALaterFailedAttemptMayHaveMigrated(): void
    {
        // Release 3 stopped before its switch, after its migration step had started: the DB may be ahead of 2.
        $journal = [self::deploy('1'), self::deploy('2'), self::deploy('3', migrations: 'unknown', status: 'failed')];

        self::assertNotNull(rollbackRefusal($journal, ['1', '2', '3'], '2', '1'));
    }

    public function testAllowsALaterFailedAttemptWithoutMigrations(): void
    {
        $journal = [self::deploy('1'), self::deploy('2'), self::deploy('3', status: 'failed')];

        self::assertNull(rollbackRefusal($journal, ['1', '2', '3'], '2', '1'));
    }

    public function testRefusesATargetOlderThanASecurityDeploy(): void
    {
        $journal = [self::deploy('1'), self::deploy('2', security: true), self::deploy('3')];

        self::assertStringContainsString('release 2 is a security deploy', (string) rollbackRefusal($journal, ['1', '2', '3'], '3', '1'));
    }

    public function testAllowsRollingBackOntoTheSecurityDeployItself(): void
    {
        $journal = [self::deploy('2', security: true), self::deploy('3')];

        self::assertNull(rollbackRefusal($journal, ['1', '2', '3'], '3', '2'));
    }

    public function testRefusesATargetThatIsNotOlderThanTheCurrentRelease(): void
    {
        $journal = [self::deploy('1'), self::deploy('2')];

        self::assertStringContainsString('not a release older', (string) rollbackRefusal($journal, ['1', '2'], '1', '2'));
        self::assertNotNull(rollbackRefusal($journal, ['1', '2'], '2', '2'));
        self::assertNotNull(rollbackRefusal($journal, ['1', '2'], '2', '9'));
    }

    public function testOrdersReleasesByTheReleasesLogNotByName(): void
    {
        // A project's own release_name need not ascend.
        $journal = [self::deploy('b'), self::deploy('a')];

        self::assertNull(rollbackRefusal($journal, ['c', 'b', 'a'], 'a', 'b'));
        self::assertNotNull(rollbackRefusal($journal, ['c', 'b', 'a'], 'b', 'a'));
    }

    public function testTheLastJournalLineOfAReleaseCounts(): void
    {
        // The same release name deployed twice (release_name forced with -o): the newer deploy decides.
        $journal = [self::deploy('2'), self::deploy('2', migrations: 'yes')];

        self::assertNotNull(rollbackRefusal($journal, ['1', '2'], '2', '1'));
    }

    public function testRollbackLinesAndOlderDeploysDoNotCount(): void
    {
        $journal = [
            self::deploy('1', migrations: 'yes'),
            self::deploy('2'),
            ['event' => 'rollback', 'from' => '3', 'to' => '2'],
            self::deploy('3'),
        ];

        self::assertNull(rollbackRefusal($journal, ['1', '2', '3'], '3', '2'));
    }

    public function testRefusesATargetThatWasNeverLive(): void
    {
        // Release 2 stopped before its switch: its code never ran against this database.
        $journal = [self::deploy('1'), self::deploy('2', status: 'failed', published: false), self::deploy('3')];

        self::assertStringContainsString('release 2 was never live', (string) rollbackRefusal($journal, ['1', '2', '3'], '3', '2'));
        self::assertStringContainsString('release 1 was never live', (string) rollbackRefusal([self::deploy('2')], ['1', '2'], '2', '1'), 'no journal line for the target');
    }

    public function testATargetThatWasPublishedOrRolledBackToWasLive(): void
    {
        // Published, then failed in a later step (deploy:cleanup, a success hook): it was live.
        self::assertNull(rollbackRefusal([self::deploy('1', status: 'failed', published: true), self::deploy('2')], ['1', '2'], '2', '1'));
        // Deployed before the journal existed, but a rollback went to it.
        self::assertNull(rollbackRefusal([['event' => 'rollback', 'from' => '2', 'to' => '1'], self::deploy('2')], ['1', '2'], '2', '1'));
    }

    public function testCandidatesAreEarlierReleasesThatWereLiveNewestFirst(): void
    {
        $journal = [self::deploy('1'), self::deploy('2', status: 'failed', published: false), self::deploy('3'), self::deploy('4')];

        self::assertSame(['3', '1'], rollbackCandidates($journal, ['1', '2', '3', '4'], '4'));
        self::assertSame(['1'], rollbackCandidates($journal, ['1', '2', '3', '4'], '3'));
        self::assertSame([], rollbackCandidates($journal, ['1', '2', '3', '4'], '1'));
        self::assertSame([], rollbackCandidates($journal, ['1', '2'], '9'), 'current not in the releases log');
    }

    public function testCombinedMigrationsVerdict(): void
    {
        self::assertSame('no', combineMigrations('no', 'no'));
        self::assertSame('unknown', combineMigrations('no', 'unknown'));
        self::assertSame('yes', combineMigrations('unknown', 'yes'));
        self::assertSame('yes', combineMigrations('yes', 'no'));
        self::assertSame('unknown', combineMigrations('no', ''));
    }

    public function testTheHoldStopsOnlyNormalDeploys(): void
    {
        self::assertFalse(holdBlocksDeploy(false, '', false));
        self::assertTrue(holdBlocksDeploy(true, '', false));
        self::assertTrue(holdBlocksDeploy(true, 'weekly', false));
        self::assertFalse(holdBlocksDeploy(true, 'security', false));
        self::assertFalse(holdBlocksDeploy(true, 'revert', false));
        self::assertFalse(holdBlocksDeploy(true, '', true));
    }

    public function testSecurityBoundaries(): void
    {
        self::assertTrue(isSecurityBoundary('security', ''));
        self::assertTrue(isSecurityBoundary('', '1'));
        self::assertFalse(isSecurityBoundary('revert', ''));
        self::assertFalse(isSecurityBoundary('', '0'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function deploy(string $release, string $migrations = 'no', bool $security = false, string $status = 'success', ?bool $published = null): array
    {
        return [
            'event' => 'deploy',
            'release' => $release,
            'sha' => 'abc',
            'lane' => $security ? 'security' : '',
            'security' => $security,
            'migrations' => $migrations,
            'status' => $status,
            'published' => $published ?? $status === 'success',
        ];
    }
}
