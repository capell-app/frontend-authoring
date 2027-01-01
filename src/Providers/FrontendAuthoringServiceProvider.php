<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility;
use Capell\FrontendAuthoring\Http\Middleware\PassThroughActivityMiddleware;
use Capell\FrontendAuthoring\Listeners\ForgetAuthoringMarkerOnLogout;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Capell\FrontendAuthoring\Support\DefaultAuthoringMarkerEligibility;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Override;
use Spatie\LaravelPackageTools\Package;

final class FrontendAuthoringServiceProvider extends AbstractPackageServiceProvider
{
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
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->register(FrontendServiceProvider::class);

        $this->mergeConfigFrom(__DIR__ . '/../../config/capell-frontend-authoring.php', 'capell-frontend-authoring');
        EncryptCookies::except(AuthoringMarker::COOKIE);
        if (! $this->app->bound(AuthoringMarkerEligibility::class)) {
            $this->app->singleton(AuthoringMarkerEligibility::class, DefaultAuthoringMarkerEligibility::class);
        }
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-frontend-authoring');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell');
        $this->registerFallbackMiddlewareAliases();
        Event::listen(Logout::class, ForgetAuthoringMarkerOnLogout::class);

        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
        });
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
}
