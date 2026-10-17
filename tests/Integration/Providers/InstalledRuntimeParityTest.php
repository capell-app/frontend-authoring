<?php

declare(strict_types=1);

use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\FrontendAuthoring\Enums\EditableRegionSurface;
use Capell\FrontendAuthoring\Http\Middleware\PassThroughActivityMiddleware;
use Capell\FrontendAuthoring\Support\EditorSurfaceRegistry;
use Capell\FrontendAuthoring\Support\EditorSurfaces\FieldEditorSurface;
use Capell\FrontendAuthoring\Support\EditorSurfaces\MediaEditorSurface;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;

it('matches fresh installed boot after in-process installation and repeated refresh', function (): void {
    InstalledRuntimeParity::assertPackage('frontend-authoring');
});

it('retains early editor surfaces and activates middleware in the public role', function (): void {
    InstalledRuntimeState::run(static function (): void {
        $app = InstalledRuntimeTestCase::boot(InstalledRuntimeParity::manifest('frontend-authoring'), false, static function (Application $app): void {
            $app->instance(RuntimeRoleResolver::class, new RuntimeRoleResolver(RuntimeRoleSelectionData::fromConfiguredValue('public')));
        }, sourceRoot: dirname(__DIR__, 3));
        expect($app->make(RuntimeRoleResolver::class)->role())->toBe(RuntimeRole::Public);
        $surfaces = $app->make(EditorSurfaceRegistry::class);
        expect($surfaces->surface(EditableRegionSurface::Field))->toBeInstanceOf(FieldEditorSurface::class)
            ->and($surfaces->surface(EditableRegionSurface::Media))->toBeInstanceOf(MediaEditorSurface::class);
        expect($app->make(Router::class)->getMiddleware())->not->toHaveKey('frontend.activity');
        $package = CapellCore::getPackage('capell-app/frontend-authoring');
        InstalledRuntimeTestCase::prepareLateInstallMigrations($app);
        InstallPackageAction::run($package);
        RefreshInstalledPackageRuntimeAction::run($package);
        RefreshInstalledPackageRuntimeAction::run($package);

        expect($app->make(EditorSurfaceRegistry::class))->toBe($surfaces);
        expect($surfaces->surface(EditableRegionSurface::Field))->toBeInstanceOf(FieldEditorSurface::class)
            ->and($surfaces->surface(EditableRegionSurface::Media))->toBeInstanceOf(MediaEditorSurface::class);
        expect($app->make(Router::class)->getMiddleware()['frontend.activity'] ?? null)->toBe(PassThroughActivityMiddleware::class);
    });
});
