<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\FrontendAuthoring\Http\Middleware\InjectAuthorisedBeacon;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Override;

final class FrontendServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime(FrontendAuthoringServiceProvider::$packageName, 'frontend');
    }

    protected function bootInstalledRuntime(): void
    {
        $incompatibility = CoreBeaconCompatibility::incompatibility();

        if ($incompatibility !== null) {
            Log::warning('Frontend Authoring is not attached to the public pages, so the Edit this page button is off.', ['reason' => $incompatibility]);

            return;
        }

        // Wrap the HTML cache and web session so shared bytes stay anonymous.
        $middleware = resolve(FrontendRouteMiddlewareRegistry::class);
        $middleware->insertBefore('web', [InjectAuthorisedBeacon::class]);
        // Late installation can activate after Core has materialised this group.
        resolve(Router::class)->middlewareGroup('capell-frontend', $middleware->all());

        resolve(FrontendHookRegistrar::class)->contribute(
            location: RenderHookLocation::BodyEnd,
            extension: new RegisterBeaconHook,
            owner: FrontendAuthoringServiceProvider::$packageName,
            key: 'frontend-authoring-beacon',
            cacheSafe: true,
        );
    }
}
