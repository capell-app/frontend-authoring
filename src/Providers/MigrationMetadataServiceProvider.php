<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/frontend-authoring', __DIR__ . '/../../database/migrations', [
                '2026_09_25_000001_create_frontend_authoring_field_revisions_table' => 'frontend_authoring_field_revisions',
            ]);
        });
    }
}
