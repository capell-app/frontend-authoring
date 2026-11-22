<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support\RenderHooks;

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Frontend\Support\Assets\PublicFrontendAssetUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Override;

final class RegisterBeaconHook implements RenderHookExtensionInterface
{
    private const string ASSET_PATH = 'vendor/capell-frontend-authoring/frontend-authoring-beacon.js';

    private const string MISSING_ASSET_WARNING = 'capell.frontend-authoring.missing-beacon-asset-warning';

    #[Override]
    public function render(RenderHookContext $context): string
    {
        // Authoring scripts belong only to the private response middleware,
        // never to render output that a host may store in its shared cache.
        return '';
    }

    public function renderForUser(?Authenticatable $user): string
    {
        if (! $user instanceof Authenticatable || config('capell-frontend-authoring.enabled') !== true || ! resolve(AdminAccessCheckerInterface::class)->isAdmin($user)) {
            return '';
        }

        $routeName = config('capell-page.frontend.route_name', 'capell-frontend.beacon');

        if (! is_string($routeName) || ! Route::has($routeName)) {
            return '';
        }

        if (! is_file(public_path(self::ASSET_PATH))) {
            $this->warnAboutMissingAsset();

            return '';
        }

        $endpoint = route($routeName, [], false);
        $asset = resolve(PublicFrontendAssetUrl::class)->to(self::ASSET_PATH);

        if ($asset === '') {
            return '';
        }

        return sprintf(
            '<script src="%s" data-endpoint="%s" defer></script>',
            e($asset),
            e($endpoint),
        );
    }

    private function warnAboutMissingAsset(): void
    {
        if (app()->bound(self::MISSING_ASSET_WARNING)) {
            return;
        }

        Log::warning('Frontend Authoring beacon asset is missing from the public vendor directory.', [
            'path' => public_path(self::ASSET_PATH),
            'publish_tags' => ['capell-frontend-authoring-assets', 'laravel-assets'],
        ]);
        app()->instance(self::MISSING_ASSET_WARNING, true);
    }
}
