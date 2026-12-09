<?php

declare(strict_types=1);

namespace Deployer\Tests;

use PHPUnit\Framework\TestCase;

use function Deployer\uncapturedMigrationTasks;

final class UncapturedMigrationTaskTest extends TestCase
{
    public function testAProjectsOwnMigrationTaskIsUncaptured(): void
    {
        $tasks = ['deploy:prepare', 'craft:migrate/content', 'lameco:migrate-practice-ids', 'deploy:symlink'];

        self::assertSame(['craft:migrate/content', 'lameco:migrate-practice-ids'], uncapturedMigrationTasks($tasks, 'craftcms'));
    }

    public function testAKnownFileOnlyTaskIsNotAMigrationStep(): void
    {
        // Moves Formie uploads on disk; it touches no database.
        $tasks = ['formie_uploads:offline', 'formie_uploads:migrate', 'craft:project-config/apply'];

        self::assertSame([], uncapturedMigrationTasks($tasks, 'craftcms'));
    }

    public function testTheRecipesOwnStepsAndTheCaptureTasksAreNotUncaptured(): void
    {
        $tasks = ['lameco:migrations:capture', 'database:migrate', 'lameco:migrations:record'];

        self::assertSame([], uncapturedMigrationTasks($tasks, 'symfony'));
        self::assertSame(['database:migrate'], uncapturedMigrationTasks($tasks, 'laravel'), "another recipe's step");
    }
}
