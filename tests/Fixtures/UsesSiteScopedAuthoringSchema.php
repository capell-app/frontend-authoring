<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Tests\Fixtures;

trait UsesSiteScopedAuthoringSchema
{
    /** @return list<string> */
    protected function dependencyMigrationSourceFiles(): array
    {
        // The optional Layout Builder runtime is registered after boot; build its schema before test transactions.
        $layoutBuilderMigrations = glob(__DIR__ . '/../../../layout-builder/database/migrations/*.php') ?: [];

        return [...parent::dependencyMigrationSourceFiles(), ...$layoutBuilderMigrations];
    }
}
