<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\RegistersExtensionAsset;
use Capell\Core\Contracts\Extensions\RegistersExtensionRenderHook;
use Capell\Frontend\Data\RenderHookContext;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\FrontendAuthoring\Actions\InstallFrontendAuthoringPackageAction;
use Capell\FrontendAuthoring\Manifest\FrontendAuthoringAssetsContribution;
use Capell\FrontendAuthoring\Manifest\FrontendAuthoringRenderHookContribution;
use Capell\FrontendAuthoring\Providers\AdminServiceProvider;
use Capell\FrontendAuthoring\Providers\FrontendAuthoringServiceProvider;
use Capell\FrontendAuthoring\Providers\FrontendServiceProvider;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

beforeEach(function (): void {
    File::deleteDirectory(public_path('vendor/capell-frontend-authoring'));
    Artisan::call('vendor:publish', [
        '--tag' => 'capell-frontend-authoring-assets',
        '--force' => true,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory(public_path('vendor/capell-frontend-authoring'));
});

it('renders one fixed marker-gated script tag for every page', function (): void {
    Route::get('/first', static fn (): string => 'first');
    Route::get('/second', static fn (): string => 'second');
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');

    $this->get('https://example.test/first');
    $hook = new RegisterBeaconHook;

    $first = $hook->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, '/first'));
    $this->get('https://example.test/second');
    $second = $hook->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, '/second'));
    $anonymousResponse = response($first);
    $markedResponse = response($second);

    expect($first)->toBe($second)
        ->toContain('src="https://example.test/vendor/capell-frontend-authoring/frontend-authoring-beacon.js"')
        ->toContain('data-endpoint="/beacon"')
        ->toContain('defer')
        ->not->toContain('window.beaconData')
        ->not->toContain('csrf-token')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey')
        ->not->toContain('/first')
        ->not->toContain('/second')
        ->and($anonymousResponse->headers->has('Vary'))->toBeFalse()
        ->and($markedResponse->headers->has('Vary'))->toBeFalse();
});

it('publishes the beacon through the package and deploy asset groups', function (): void {
    $packagePath = dirname(__DIR__, 2);
    $expectedDestination = public_path('vendor/capell-frontend-authoring');
    $packagePublishPaths = ServiceProvider::pathsToPublish(
        FrontendAuthoringServiceProvider::class,
        'capell-frontend-authoring-assets',
    );
    $deployPublishPaths = ServiceProvider::pathsToPublish(
        FrontendAuthoringServiceProvider::class,
        'laravel-assets',
    );
    $packageSource = array_key_first($packagePublishPaths);
    $deploySource = array_key_first($deployPublishPaths);

    expect($packagePublishPaths)->toHaveCount(1)
        ->and(is_string($packageSource) ? realpath($packageSource) : false)->toBe(realpath($packagePath . '/resources/dist'))
        ->and($packagePublishPaths[$packageSource] ?? null)->toBe($expectedDestination)
        ->and($deployPublishPaths)->toHaveCount(1)
        ->and(is_string($deploySource) ? realpath($deploySource) : false)->toBe(realpath($packagePath . '/resources/dist'))
        ->and($deployPublishPaths[$deploySource] ?? null)->toBe($expectedDestination)
        ->and(is_file(public_path('vendor/capell-frontend-authoring/frontend-authoring-beacon.js')))->toBeTrue();
});

it('warns once and stays silent when the published beacon is missing', function (): void {
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    $this->get('https://example.test/missing-asset');
    File::delete(public_path('vendor/capell-frontend-authoring/frontend-authoring-beacon.js'));
    $log = Log::spy();
    $hook = new RegisterBeaconHook;

    expect($hook->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, null)))->toBe('')
        ->and($hook->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, null)))->toBe('');

    $log->shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Frontend Authoring beacon asset is missing from the public vendor directory.'
            && $context['path'] === public_path('vendor/capell-frontend-authoring/frontend-authoring-beacon.js'));
});

it('registers the hook through the frontend registrar as cache safe', function (): void {
    resolve(FrontendHookRegistrar::class)->contribute(
        location: RenderHookLocation::BodyEnd,
        extension: new RegisterBeaconHook,
        owner: 'capell-app/frontend-authoring',
        key: 'frontend-authoring-beacon',
        cacheSafe: true,
    );
    resolve(FrontendHookRegistrar::class)->contribute(
        location: RenderHookLocation::BodyEnd,
        extension: new RegisterBeaconHook,
        owner: 'capell-app/frontend-authoring',
        key: 'frontend-authoring-beacon',
        cacheSafe: true,
    );

    $html = resolve(RenderHookRegistry::class)->renderAll(RenderHookLocation::BodyEnd);
    $contributions = collect(resolve(RenderHookRegistry::class)->contributions()[RenderHookLocation::BodyEnd->value] ?? [])
        ->where('key', 'frontend-authoring-beacon');
    $contribution = $contributions->first();

    expect($html)->toContain('frontend-authoring-beacon.js')
        ->and($contributions)->toHaveCount(1)
        ->and($contribution['cacheSafe'] ?? null)->toBeTrue();
});

it('uses the package hook when the installed Core page-data component is inert', function (): void {
    $contributions = resolve(RenderHookRegistry::class)->contributions()[RenderHookLocation::BodyEnd->value] ?? [];

    expect(CoreBeaconCompatibility::supportsPackageHook())->toBeTrue()
        ->and(collect($contributions)->where('key', 'frontend-authoring-beacon'))->toHaveCount(1);
});

it('registers and renders the beacon hook from the installed package provider', function (): void {
    Route::get('/first', static fn (): string => 'first');
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');

    $this->get('https://example.test/first');

    $contributions = resolve(RenderHookRegistry::class)->contributions()[RenderHookLocation::BodyEnd->value] ?? [];
    $beaconContributions = collect($contributions)->where('key', 'frontend-authoring-beacon');
    $html = resolve(RenderHookRegistry::class)->renderAll(RenderHookLocation::BodyEnd);

    expect(app()->getProvider(FrontendServiceProvider::class))->toBeInstanceOf(FrontendServiceProvider::class)
        ->and($beaconContributions)->toHaveCount(1)
        ->and($html)->toContain('frontend-authoring-beacon.js');
});

it('declares the frontend provider, hook, and published asset in the package manifest', function (): void {
    $manifest = json_decode(
        File::get(__DIR__ . '/../../capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    if (! is_array($manifest)) {
        throw new RuntimeException('The package manifest must decode to an array.');
    }

    $contributions = collect(is_array($manifest['contributes'] ?? null) ? $manifest['contributes'] : []);
    $hook = $contributions->firstWhere('class', FrontendAuthoringRenderHookContribution::class);
    $asset = $contributions->firstWhere('class', FrontendAuthoringAssetsContribution::class);
    $providers = is_array($manifest['providers'] ?? null) ? $manifest['providers'] : [];
    $frontendProviders = is_array($providers['frontend'] ?? null)
        ? $providers['frontend']
        : [];
    $adminProviders = is_array($providers['admin'] ?? null)
        ? $providers['admin']
        : [];

    expect($adminProviders)->toContain(AdminServiceProvider::class)
        ->and($frontendProviders)->toContain(
            FrontendServiceProvider::class,
        )
        ->and($hook)->toMatchArray([
            'type' => 'render-hook',
            'hookClass' => RegisterBeaconHook::class,
            'location' => 'bodyEnd',
            'keys' => ['frontend-authoring-beacon'],
            'cacheSafe' => true,
        ])
        ->and($asset)->toMatchArray([
            'type' => 'asset',
            'surface' => 'frontend',
            'assets' => ['resources/dist/frontend-authoring-beacon.js'],
        ])
        ->and(data_get($manifest, 'actions.install'))->toBe(InstallFrontendAuthoringPackageAction::class)
        ->and(class_implements(FrontendAuthoringRenderHookContribution::class))->toContain(RegistersExtensionRenderHook::class)
        ->and(class_implements(FrontendAuthoringAssetsContribution::class))->toContain(RegistersExtensionAsset::class)
        ->and(is_file(__DIR__ . '/../../resources/dist/frontend-authoring-beacon.js'))->toBeTrue()
        ->and((new RegisterBeaconHook)->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, null)))->not->toBeEmpty();
});

it('keeps the static asset generic, marker-gated, and navigation-safe', function (): void {
    $script = File::get(__DIR__ . '/../../resources/dist/frontend-authoring-beacon.js');

    expect($script)
        ->toContain('capell_authoring=')
        ->toContain("cookie.trim() === 'capell_authoring=1'")
        ->toContain('new URL(endpointAttribute, window.location.origin)')
        ->toContain('endpoint.origin === window.location.origin')
        ->toContain('sessionStorage')
        ->toContain("credentials: 'same-origin'")
        ->toContain('window.location.href')
        ->toContain('livewire:navigated')
        ->toContain('inertia:navigate')
        ->toContain('lastRequestedUrl')
        ->toContain('payload.scripts')
        ->not->toContain('window.beaconData')
        ->not->toContain('csrf_token');
});

it('removes page-data layout gates without changing the generic hook output', function (): void {
    $themeLayout = File::get(dirname(__DIR__, 3) . '/theme-foundation/resources/views/app.blade.php');
    $inertiaLayout = File::get(dirname(__DIR__, 3) . '/inertia/resources/views/app.blade.php');

    expect($themeLayout)
        ->not->toContain('<x-capell::page-data />')
        ->and($inertiaLayout)->not->toContain('<x-capell::page-data />');
});

it('keeps the compatibility page-data component inert', function (): void {
    $rendered = view('capell::components.page-data')->render();

    expect(trim($rendered))->toBe('')
        ->not->toContain('window.beaconData')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey');
});
