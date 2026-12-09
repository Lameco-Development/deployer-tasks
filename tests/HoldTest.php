<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\holdBlocksDeploy;

final class HoldTest extends TestCase
{
    public function testTheHoldStopsOnlyNormalDeploys(): void
    {
        self::assertFalse(holdBlocksDeploy(false, '', false));
        self::assertTrue(holdBlocksDeploy(true, '', false));
        self::assertTrue(holdBlocksDeploy(true, 'normal', false));
        self::assertFalse(holdBlocksDeploy(true, 'security', false));
        self::assertFalse(holdBlocksDeploy(true, 'revert', false));
        self::assertFalse(holdBlocksDeploy(true, '', true));
    }
}
