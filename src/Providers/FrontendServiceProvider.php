<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Illuminate\Support\ServiceProvider;

final class FrontendServiceProvider extends ServiceProvider
{
    private bool $registered = false;

    public function boot(): void
    {
        if ($this->registered
            || ! CapellCore::isPackageInstalled(FrontendAuthoringServiceProvider::$packageName)
            || ! CoreBeaconCompatibility::supportsPackageHook()) {
            return;
        }

        resolve(FrontendHookRegistrar::class)->contribute(
            location: RenderHookLocation::BodyEnd,
            extension: new RegisterBeaconHook,
            owner: FrontendAuthoringServiceProvider::$packageName,
            key: 'frontend-authoring-beacon',
            cacheSafe: true,
        );

        $this->registered = true;
    }
}
