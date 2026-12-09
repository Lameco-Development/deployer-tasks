<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\unknownMigrationTasks;

final class UnknownMigrationTaskTest extends TestCase
{
    public function testAProjectsOwnMigrationTaskIsUnknown(): void
    {
        $tasks = ['deploy:prepare', 'craft:migrate/content', 'lameco:migrate-practice-ids', 'deploy:symlink'];

        self::assertSame(['craft:migrate/content', 'lameco:migrate-practice-ids'], unknownMigrationTasks($tasks, 'craftcms'));
    }

    public function testAKnownFileOnlyTaskIsNotAMigrationStep(): void
    {
        // Moves Formie uploads on disk; it touches no database.
        $tasks = ['formie_uploads:offline', 'formie_uploads:migrate', 'craft:project-config/apply'];

        self::assertSame([], unknownMigrationTasks($tasks, 'craftcms'));
    }

    public function testTheRecipesOwnStepsAndTheDetectionAreNotUnknown(): void
    {
        $tasks = ['lameco:migrations:detect', 'database:migrate'];

        self::assertSame([], unknownMigrationTasks($tasks, 'symfony'));
        self::assertSame(['database:migrate'], unknownMigrationTasks($tasks, 'laravel'), "another recipe's step");
    }
}
