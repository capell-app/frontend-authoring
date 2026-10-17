<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\AdminPanelExtender;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\FrontendAuthoring\Filament\Extenders\AuthoringMarkerPanelExtender;
use Capell\FrontendAuthoring\Listeners\ForgetAuthoringMarkerOnLogout;
use Capell\FrontendAuthoring\Providers\AdminServiceProvider;
use Capell\FrontendAuthoring\Providers\FrontendAuthoringServiceProvider;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;

it('registers authoring package metadata for install workflows', function (): void {
    $package = CapellCore::getPackage(FrontendAuthoringServiceProvider::$packageName);

    expect($package->name)->toBe('capell-app/frontend-authoring')
        ->and($package->serviceProviderClass)->toBe(FrontendAuthoringServiceProvider::class)
        ->and($package->path)->toBe(realpath(__DIR__ . '/../../../'))
        ->and($package->getDescription())->toBe('In-page (frontend) editing for Capell: an admin-only beacon adds inline edit controls to live pages without leaking any editor markup or signed URLs into public or cached output.');
});

it('registers the panel middleware and logout listener once across repeated refresh', function (): void {
    $application = resolve(Application::class);
    $adminProvider = $application->getProvider(AdminServiceProvider::class);
    $frontendAuthoringProvider = $application->getProvider(FrontendAuthoringServiceProvider::class);

    if (! $adminProvider instanceof AdminServiceProvider || ! $frontendAuthoringProvider instanceof FrontendAuthoringServiceProvider) {
        throw new RuntimeException('The frontend authoring providers were not registered.');
    }

    $package = CapellCore::getPackage(FrontendAuthoringServiceProvider::$packageName);
    RefreshInstalledPackageRuntimeAction::run($package);
    RefreshInstalledPackageRuntimeAction::run($package);

    $panelExtenders = collect($application->tagged(AdminPanelExtender::TAG))
        ->filter(static fn (mixed $extender): bool => $extender instanceof AuthoringMarkerPanelExtender);
    $listeners = resolve(Dispatcher::class)->getRawListeners();
    $logoutListeners = [];
    if (is_array($listeners) && is_array($listeners[Logout::class] ?? null)) {
        $logoutListeners = $listeners[Logout::class];
    }

    $logoutListeners = collect($logoutListeners)
        ->filter(static fn (mixed $listener): bool => $listener === ForgetAuthoringMarkerOnLogout::class);

    expect($panelExtenders)->toHaveCount(1)
        ->and($logoutListeners)->toHaveCount(1);
});

it('registers the package hook while the Core compatibility guard is open', function (): void {
    $contributions = resolve(RenderHookRegistry::class)->contributions();
    $hookEntries = collect(array_key_exists('bodyEnd', $contributions) ? $contributions['bodyEnd'] : [])
        ->filter(static fn (array $entry): bool => isset($entry['key']) && $entry['key'] === 'frontend-authoring-beacon');

    expect(CoreBeaconCompatibility::supportsPackageHook())->toBeTrue()
        ->and($hookEntries)->toHaveCount(1)
        ->and(class_exists(RegisterBeaconHook::class))->toBeTrue();
});
