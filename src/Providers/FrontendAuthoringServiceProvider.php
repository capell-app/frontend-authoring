<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Http\Middleware\PassThroughActivityMiddleware;
use Capell\FrontendAuthoring\Listeners\ForgetAuthoringMarkerOnLogout;
use Capell\FrontendAuthoring\Livewire\EditRegionField;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Capell\FrontendAuthoring\Support\DefaultAuthoringMarkerEligibility;
use Capell\FrontendAuthoring\Support\EditableRegionRegistry;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Capell\FrontendAuthoring\Support\EditorSurfaceRegistry;
use Capell\FrontendAuthoring\Support\EditorSurfaces\FieldEditorSurface;
use Capell\FrontendAuthoring\Support\EditorSurfaces\MediaEditorSurface;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Override;
use Spatie\LaravelPackageTools\Package;

final class FrontendAuthoringServiceProvider extends AbstractPackageServiceProvider
{
    private const string EVENT_LISTENERS_REGISTERED = 'capell.frontend-authoring.event-listeners-registered';

    public static string $name = 'capell-frontend-authoring';

    public static string $packageName = 'capell-app/frontend-authoring';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasAssets()
            ->hasMigration('2026_09_25_000001_create_frontend_authoring_field_revisions_table');
    }

    #[Override]
    public function boot(): void
    {
        parent::boot();
        $this->registerLaravelAssetPublishGroup();

        if (! $this->isPackageInstalled()) {
            return;
        }

        $this->app->register(FrontendServiceProvider::class);
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-frontend-authoring');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell');
        $this->registerFallbackMiddlewareAliases();
        $this->registerAuthorizationGates();
        if (! $this->app->bound(self::EVENT_LISTENERS_REGISTERED)) {
            Event::listen(Logout::class, ForgetAuthoringMarkerOnLogout::class);
            $this->app->instance(self::EVENT_LISTENERS_REGISTERED, true);
        }

        Livewire::component('capell-frontend-authoring.edit-region-field', EditRegionField::class);
        $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->mergeConfigFrom(__DIR__ . '/../../config/capell-frontend-authoring.php', 'capell-frontend-authoring');
        EncryptCookies::except(AuthoringMarker::COOKIE);
        if (! $this->app->bound(AuthoringMarkerEligibility::class)) {
            $this->app->singleton(AuthoringMarkerEligibility::class, DefaultAuthoringMarkerEligibility::class);
        }

        $this->app->singleton(EditableRegionRegistry::class, fn (): EditableRegionRegistry => new EditableRegionRegistry);
        $this->app->singleton(EditableRegionSigner::class, fn (): EditableRegionSigner => new EditableRegionSigner);
        $this->app->singleton(EditorSurfaceRegistry::class, function (): EditorSurfaceRegistry {
            $registry = new EditorSurfaceRegistry;
            $registry->register(new FieldEditorSurface);
            $registry->register(new MediaEditorSurface);

            return $registry;
        });
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    private function registerLaravelAssetPublishGroup(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__ . '/../../resources/dist' => public_path('vendor/' . self::$name),
        ], 'laravel-assets');
    }

    private function registerFallbackMiddlewareAliases(): void
    {
        if (array_key_exists('frontend.activity', Route::getMiddleware())) {
            return;
        }

        Route::aliasMiddleware('frontend.activity', PassThroughActivityMiddleware::class);
    }

    private function registerAuthorizationGates(): void
    {
        if (Gate::has('frontend-authoring.edit')) {
            return;
        }

        Gate::define(
            'frontend-authoring.edit',
            static fn (
                AuthenticatableContract $user,
                ?PageUrl $pageUrl = null,
                ?EditableRegionPayloadData $payload = null,
            ): bool => false,
        );
    }
}
