<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\RegistersExtensionAsset;
use Capell\Core\Contracts\Extensions\RegistersExtensionRenderHook;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\FrontendAuthoring\Actions\InstallFrontendAuthoringPackageAction;
use Capell\FrontendAuthoring\Http\Middleware\InjectAuthorisedBeacon;
use Capell\FrontendAuthoring\Manifest\FrontendAuthoringAssetsContribution;
use Capell\FrontendAuthoring\Manifest\FrontendAuthoringRenderHookContribution;
use Capell\FrontendAuthoring\Providers\AdminServiceProvider;
use Capell\FrontendAuthoring\Providers\FrontendAuthoringServiceProvider;
use Capell\FrontendAuthoring\Providers\FrontendServiceProvider;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\NodeTestAssertions;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

beforeEach(function (): void {
    $user = new User;
    $this->actingAs($user);
    request()->setUserResolver(static fn (): User => $user);
    $checker = Mockery::mock(AdminAccessCheckerInterface::class);
    $checker->allows('isAdmin')->andReturnTrue();
    app()->instance(AdminAccessCheckerInterface::class, $checker);

    File::deleteDirectory(public_path('vendor/capell-frontend-authoring'));
    Artisan::call('vendor:publish', [
        '--tag' => 'capell-frontend-authoring-assets',
        '--force' => true,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory(public_path('vendor/capell-frontend-authoring'));
});

it('renders the fixed beacon script for authorised users', function (): void {
    Route::get('/first', static fn (): string => 'first');
    Route::get('/second', static fn (): string => 'second');
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');

    $this->get('https://example.test/first');
    $hook = new RegisterBeaconHook;

    $first = $hook->renderForUser(request()->user());
    $this->get('https://example.test/second');
    $second = $hook->renderForUser(request()->user());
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

    expect($hook->renderForUser(request()->user()))->toBe('')
        ->and($hook->renderForUser(request()->user()))->toBe('');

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

    expect($html)->toBe('')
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
        ->and($html)->toBe('');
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
        ->and((new RegisterBeaconHook)->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, null)))->toBe('');
});

it('requests bootstrap scripts only for marked same-origin pages and backs off safely across navigation', function (): void {
    NodeTestAssertions::assertPasses('tests/JavaScript/frontend-authoring-beacon.test.mjs');
});

it('keeps the compatibility page-data component inert', function (): void {
    $rendered = view('capell::components.page-data')->render();

    expect(trim($rendered))->toBe('')
        ->not->toContain('window.beaconData')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey');
});

it('keeps anonymous output free of the beacon even with a forged marker', function (): void {
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    request()->cookies->set('capell_authoring', '1');
    request()->setUserResolver(static fn (): null => null);

    expect((new RegisterBeaconHook)->render(new RenderHookContext(RenderHookLocation::BodyEnd->value, null)))->toBe('');
});

it('does not render the beacon for a non-admin or when authoring is disabled', function (bool $enabled, bool $admin): void {
    config(['capell-frontend-authoring.enabled' => $enabled]);
    $checker = Mockery::mock(AdminAccessCheckerInterface::class);
    $checker->allows('isAdmin')->andReturn($admin);
    app()->instance(AdminAccessCheckerInterface::class, $checker);
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');

    expect((new RegisterBeaconHook)->renderForUser(new User))->toBe('');
})->with([[true, false], [false, true]]);

it('injects the authorised beacon after anonymous cache rendering without changing stored bytes', function (): void {
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    $request = Request::create('https://example.test/page');
    $user = new User;
    $request->setUserResolver(static fn (): User => $user);
    $storedHtml = '<html><body>Shared page</body></html>';
    $storedResponse = response($storedHtml, 200, ['Content-Type' => 'text/html', 'ETag' => 'shared', 'Content-Length' => '42']);
    $response = resolve(InjectAuthorisedBeacon::class)->handle($request, function (Request $request) use ($storedResponse): ResponseFactory|Response {
        $request->setUserResolver(static fn (): null => null);

        return clone $storedResponse;
    });

    expect($storedResponse->getContent())->toBe($storedHtml)
        ->and($response->getContent())->toContain('frontend-authoring-beacon.js')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->has('ETag'))->toBeFalse()
        ->and($response->headers->has('Content-Length'))->toBeFalse()
        ->and($request->user())->toBeNull();
});

it('does not inject a beacon into anonymous cached HTML', function (): void {
    $request = Request::create('https://example.test/page');
    $request->setUserResolver(static fn (): null => null);

    $html = '<html><body>Shared page</body></html>';
    $response = resolve(InjectAuthorisedBeacon::class)->handle($request, static fn (): ResponseFactory|Response => response($html, 200, ['Content-Type' => 'text/html']));

    expect($response->getContent())->toBe($html)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeFalse();
});

it('injects the private beacon into cached documents with omitted document end tags', function (string $html): void {
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    $request = Request::create('https://example.test/page');
    $request->setUserResolver(static fn (): User => new User);

    $storedResponse = response($html, 200, [
        'Content-Type' => 'text/html',
        'Cache-Control' => 'public, max-age=300',
        'X-Frontend-Cache' => 'HIT',
        'ETag' => 'shared',
    ]);

    $response = resolve(InjectAuthorisedBeacon::class)->handle($request, static fn (): Response => clone $storedResponse);
    $content = $response->getContent();
    assert(is_string($content));

    expect($storedResponse->getContent())->toBe($html)
        ->and($content)->toContain('<h1>Shared page</h1>')->toContain('frontend-authoring-beacon.js')
        ->and(substr_count($content, 'frontend-authoring-beacon.js'))->toBe(1)
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->has('X-Frontend-Cache'))->toBeFalse()
        ->and($response->headers->has('ETag'))->toBeFalse();
})->with([
    'omitted body and html end tags' => ['<!doctype html><html lang="en"><head><title>Shared</title></head><body><h1>Shared page</h1>'],
    'omitted body end tag' => ['<!doctype html><html lang="en"><head><title>Shared</title></head><body><h1>Shared page</h1></html>'],
    'implicit document elements' => ['<!doctype html><title>Shared</title><h1>Shared page</h1>'],
]);

it('leaves html fragments and anonymous minified documents undecorated', function (string $html, bool $authenticated): void {
    $request = Request::create('https://example.test/page');
    $request->setUserResolver(static fn (): ?User => $authenticated ? new User : null);

    $response = resolve(InjectAuthorisedBeacon::class)->handle($request, static fn (): ResponseFactory|Response => response($html, 200, ['Content-Type' => 'text/html']));

    expect($response->getContent())->toBe($html)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeFalse();
})->with([
    'authenticated fragment' => ['<main><h1>Shared page</h1></main>', true],
    'anonymous minified document' => ['<!doctype html><html lang="en"><body><h1>Shared page</h1>', false],
]);

it('resolves the authenticated web session after an anonymous response has rendered', function (): void {
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    Route::get('/private-beacon-session', static function (): ResponseFactory|Response {
        request()->setUserResolver(static fn (): null => null);

        return response('<html><body>Shared page</body></html>', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=300',
            'X-Frontend-Cache' => 'HIT',
        ]);
    })->middleware([InjectAuthorisedBeacon::class, 'web']);

    $user = User::factory()->create();
    auth()->forgetGuards();
    $sessionKey = auth()->guard()->getName();
    $this->withSession([$sessionKey => $user->getAuthIdentifier()]);
    auth()->forgetGuards();

    $response = $this->get('/private-beacon-session');

    $response->assertOk()->assertSee('frontend-authoring-beacon.js');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->has('X-Frontend-Cache'))->toBeFalse();
});

it('keeps real shared cache hits clean while adding the administrator beacon privately', function (): void {
    config(['capell-html-cache.enabled' => true, 'capell-html-cache.write_enabled' => true]);
    Storage::fake('page_cache');
    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create([
        'scheme' => 'https', 'domain' => 'beacon-cache.test', 'path' => null,
    ]);
    Route::post('/beacon', static fn (): string => 'beacon')->name('capell-frontend.beacon');
    $url = 'https://beacon-cache.test/beacon-cache';
    $request = Request::create($url);
    app()->instance('request', $request);
    resolve(HtmlCachePublicationGuard::class)->capture($request);
    $html = '<html><body>Cached page</body></html>';
    expect(resolve(PageCache::class)->cache($request, response($html, 200, ['Content-Type' => 'text/html'])))->toBeTrue();
    config(['capell-html-cache.cache_skip_authenticated' => false]);
    Route::get('/beacon-cache', static fn (): ResponseFactory|Response => response('origin', 200, ['Content-Type' => 'text/html']))
        ->middleware([InjectAuthorisedBeacon::class, 'web', 'frontend.cache']);
    $user = User::factory()->create();
    auth()->forgetGuards();
    $sessionKey = auth()->guard()->getName();
    $this->withSession([$sessionKey => $user->getAuthIdentifier()]);
    auth()->forgetGuards();

    $response = $this->get($url);
    $response->assertOk()->assertSee('Cached page')->assertSee('frontend-authoring-beacon.js');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(resolve(PageCache::class)->getCachePage(Request::create($url)))->not->toContain('frontend-authoring-beacon.js')
        ->not->toContain('capell-edit-page-button')
        ->not->toContain('Edit this page');

    $this->flushSession();
    auth()->forgetGuards();
    $guest = $this->get($url);
    $guest->assertOk()->assertSee('Cached page')
        ->assertDontSee('frontend-authoring-beacon.js')
        ->assertDontSee('capell-edit-page-button')
        ->assertDontSee('Edit this page');
    expect($guest->headers->get('X-Frontend-Cache'))->toBe('HIT');
});
