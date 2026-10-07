<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Actions\BuildAuthoringBannerContextAction;
use Capell\FrontendAuthoring\Actions\BuildEditableRegionManifestAction;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    Config::set('capell-frontend-authoring.enabled', true);
    Config::set('capell-html-cache.enabled', true);
    Config::set('capell-html-cache.write_enabled', true);
});

function fakeAdminAccessChecker(bool $isAdmin = true): void
{
    app()->instance(AdminAccessCheckerInterface::class, new readonly class($isAdmin) implements AdminAccessCheckerInterface
    {
        public function __construct(private bool $isAdmin) {}

        public function isAdmin(Authenticatable $user): bool
        {
            return $this->isAdmin;
        }
    });
}

function allowFrontendAuthoringEditsForBeaconTests(): void
{
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => $ability === 'frontend-authoring.edit' ? true : null);
}

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Symfony\Component\HttpFoundation\Response>
 */
function postSameOriginBeacon(string $url, array $headers = []): TestResponse
{
    $scheme = (string) parse_url($url, PHP_URL_SCHEME);
    $host = (string) parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);
    $origin = $scheme . '://' . $host . (is_int($port) ? ':' . $port : '');

    return postJson($origin . '/beacon', ['url' => $url], [
        'Host' => $host . (is_int($port) ? ':' . $port : ''),
        'X-Forwarded-Proto' => $scheme,
    ] + $headers);
}

function frontendAuthoringFrontendRenderBudgetMilliseconds(): float
{
    $manifest = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    return (float) data_get($manifest, 'performance.frontendRenderBudgetMs', 20);
}

it('returns 404 if no site domain', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    $response = postSameOriginBeacon('https://example.com/foo');

    $response->assertStatus(404);
});

it('returns no authoring payload for authenticated non-admin users', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);
    $this->withCookie(AuthoringMarker::COOKIE, '1');

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    $siteDomain = SiteDomain::factory()->for($site)->for($language)->create();

    $response = postSameOriginBeacon($siteDomain->full_url);

    $response->assertOk();
    $response->assertExactJson([]);
    $response->assertJsonMissingPath('user');
});

it('returns beacon scripts for admin user with url', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = postSameOriginBeacon($page->pageUrl->full_url);

    $response->assertOk();
    $response->assertJsonStructure([
        'scripts',
    ]);

    expect($response->json('scripts.0'))
        ->toContain('CapellFrontendAuthoring')
        ->toContain('edit_url')
        ->toContain('capell-authoring-overlay-layer')
        ->toContain('capell-authoring-editing')
        ->toContain('capell-authoring-control')
        ->toContain('capell-authoring-dock')
        ->toContain('Admin editing')
        ->toContain('Not cached')
        ->toContain('Edit page')
        ->toContain(':count editable areas')
        ->not->toContain('capell-frontend-authoring::');
});

it('does not expose editable region urls to admins without frontend authoring permission', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = postSameOriginBeacon($page->pageUrl->full_url);

    $response->assertOk();

    expect($response->json('scripts.0'))
        ->toContain('CapellFrontendAuthoring')
        ->not->toContain('/authoring/regions/')
        ->not->toContain('recordKey')
        ->not->toContain('meta.description');
});

it('returns page and html cache context in admin authoring banner script', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create(['name' => 'Company page']);
    $page->forceFill([
        'updated_by' => $user->getKey(),
        'updated_at' => now()->subMinutes(12),
    ])->saveQuietly();
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create([
        'url' => '/company',
    ]);

    CachedModelUrl::query()->create([
        'url' => $pageUrl->full_url,
        'url_hash' => CachedModelUrl::hashUrl($pageUrl->full_url),
        'path' => $pageUrl->url,
        'site_id' => $site->getKey(),
        'site_domain_id' => $pageUrl->siteDomain?->getKey(),
        'language_id' => $language->getKey(),
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now()->subMinutes(5),
        'last_seen_at' => now()->subMinutes(5),
    ]);

    $response = postSameOriginBeacon($pageUrl->full_url);

    $response->assertOk();

    expect($response->json('scripts.0'))
        ->toContain('Company page')
        ->toContain('/company')
        ->toContain('HTML cached')
        ->toContain('Test User')
        ->toContain('--capell-authoring-bottom-offset');
});

it('keeps the admin beacon inside a bounded query budget and renders its script inside the declared frontend budget', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create(['name' => 'Budget page']);
    $page->forceFill([
        'updated_by' => $user->getKey(),
        'updated_at' => now()->subMinutes(5),
    ])->saveQuietly();
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create([
        'url' => '/budget',
    ]);

    // Flush deferred fixture work before measuring the request itself.
    defer()->invoke();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = postSameOriginBeacon($pageUrl->full_url);

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $response->assertOk();

    $banner = BuildAuthoringBannerContextAction::run($pageUrl);
    $regions = BuildEditableRegionManifestAction::run($pageUrl, $user);

    view('capell::authoring.bootstrap-script', [
        'banner' => $banner,
        'regions' => $regions,
    ])->render();

    $startedAt = hrtime(true);
    $script = view('capell::authoring.bootstrap-script', [
        'banner' => $banner,
        'regions' => $regions,
    ])->render();
    $renderMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;

    expect($queryCount)->toBeLessThanOrEqual(14)
        ->and($renderMilliseconds)->toBeLessThanOrEqual(frontendAuthoringFrontendRenderBudgetMilliseconds())
        ->and($response->json('scripts.0'))->toContain('CapellFrontendAuthoring')
        ->and($script)->toContain('CapellFrontendAuthoring');
});

it('escapes hostile page and editor names in admin authoring banner script', function (): void {
    $user = User::factory()->create([
        'name' => 'Editor <script>alert("editor")</script>',
    ]);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create([
        'name' => '<img src=x onerror=alert("page")>',
    ]);
    $page->forceFill([
        'updated_by' => $user->getKey(),
        'updated_at' => now()->subMinutes(12),
    ])->saveQuietly();
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create([
        'url' => '/hostile',
    ]);

    $response = postSameOriginBeacon($pageUrl->full_url);

    $response->assertOk();

    $script = $response->json('scripts.0');

    expect($script)
        ->not->toContain('<img src=x')
        ->not->toContain('<script>alert')
        ->toContain('title.textContent = bannerContext.page')
        ->toContain('\u003Cimg src=x')
        ->toContain('\u003Cscript\u003Ealert');
});

it('does not return authoring scripts for cross-origin admin beacons', function (): void {
    $user = User::factory()->create();
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = postSameOriginBeacon($page->pageUrl->full_url, [
        'Origin' => 'https://attacker.example',
        'Sec-Fetch-Site' => 'cross-site',
    ]);

    $response->assertOk();
    $response->assertExactJson([]);
    $response->assertJsonMissingPath('scripts');
    $response->assertJsonMissingPath('user');

    expect($response->getContent())
        ->not->toContain('CapellFrontendAuthoring')
        ->not->toContain('capell-authoring')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey');
});

it('does not return authoring scripts when the posted url origin differs from the beacon request origin', function (): void {
    $user = User::factory()->create();
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()
        ->for($site)
        ->for($language)
        ->create([
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
            'status' => true,
        ]);
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = postJson(route('capell-frontend.beacon'), ['url' => $page->pageUrl->full_url], [
        'Host' => 'admin.example.test',
        'X-Forwarded-Proto' => 'https',
    ]);

    $response->assertOk();
    $response->assertExactJson([]);
    $response->assertJsonMissingPath('scripts');
    $response->assertJsonMissingPath('user');

    expect($response->getContent())
        ->not->toContain('CapellFrontendAuthoring')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey');
});

it('does not return authoring scripts or metadata for non-admin authenticated user', function (): void {
    $user = User::factory()->create();
    actingAs($user);

    fakeAdminAccessChecker(false);

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = postSameOriginBeacon($page->pageUrl->full_url);

    $response->assertOk();
    $response->assertJsonMissingPath('scripts');
    $response->assertJsonMissingPath('user');
    $response->assertJsonMissingPath('editable_regions');
    $response->assertJsonMissingPath('editor_html');

    expect($response->getContent())
        ->not->toContain('CapellFrontendAuthoring')
        ->not->toContain('capell-authoring')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey')
        ->not->toContain('meta.description');
});

it('returns no authoring payload or session cookie for guests', function (): void {
    $site = Site::factory()->create();
    $language = Language::factory()->create();
    $siteDomain = SiteDomain::factory()->for($site)->for($language)->create();

    $response = postSameOriginBeacon($siteDomain->full_url);

    $response->assertOk();
    $response->assertExactJson([]);
    $response->assertJsonMissing(['user']);

    expect($response->baseResponse->headers->getCookies())->toBe([]);

    expect($response->getContent())
        ->not->toContain('CapellFrontendAuthoring')
        ->not->toContain('capell-authoring')
        ->not->toContain('edit_url')
        ->not->toContain('recordKey')
        ->not->toContain('meta.description');
});

it('keeps anonymous html cache hits viable after the browser calls the beacon', function (): void {
    Storage::fake('page_cache');

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create([
        'scheme' => 'https',
        'domain' => 'cache-composition.test',
        'path' => null,
    ]);

    $firstRequest = Request::create(
        'https://cache-composition.test/cache-composition',
        Symfony\Component\HttpFoundation\Request::METHOD_GET,
    );
    app()->instance('request', $firstRequest);
    resolve(HtmlCachePublicationGuard::class)->capture($firstRequest);
    resolve(PageCache::class)->cache(
        $firstRequest,
        response(
            '<html><body>Cache composition</body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    );

    expect(resolve(PageCache::class)->getCachePage($firstRequest))->toContain('Cache composition');

    $beacon = postSameOriginBeacon('https://cache-composition.test/cache-composition');

    $beacon->assertOk()->assertExactJson([]);
    expect($beacon->baseResponse->headers->getCookies())->toBe([]);

    $secondRequest = Request::create(
        'https://cache-composition.test/cache-composition',
        Symfony\Component\HttpFoundation\Request::METHOD_GET,
    );
    app()->instance('request', $secondRequest);
    $secondPage = resolve(HtmlCacheMiddleware::class)->handle(
        $secondRequest,
        static fn (): Response => response('origin response', 200, ['Content-Type' => 'text/html']),
    );

    expect($secondPage->isOk())->toBeTrue()
        ->and($secondPage->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($secondPage->headers->getCookies())->toBe([]);
});

it('rejects oversized beacon urls', function (): void {
    $response = postJson(route('capell-frontend.beacon'), [
        'url' => 'https://example.com/' . str_repeat('a', 2049),
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['url']);
});

it('throttles beacon requests', function (): void {
    foreach (range(1, 60) as $requestNumber) {
        $response = postJson(route('capell-frontend.beacon'), [
            'url' => 'https://example.com/foo',
        ]);

        $response->assertOk();
    }

    $response = postJson(route('capell-frontend.beacon'), [
        'url' => 'https://example.com/foo',
    ]);

    $response->assertTooManyRequests();
});

it('renders page data without throwing when configured beacon route is missing', function (): void {
    Config::set('capell-page.frontend.route_name', 'capell-frontend.missing-beacon');

    $rendered = view('capell::components.page-data')->render();

    expect($rendered)->toBe('');
});

it('keeps the compatibility page-data component free of executable beacon code', function (): void {
    $rendered = view('capell::components.page-data')->render();

    expect($rendered)
        ->toBe('')
        ->not->toContain('window.beaconData')
        ->not->toContain('requestIdleCallback')
        ->not->toContain('fetch(');
});

it('page data does not render authoring metadata into cached html', function (): void {
    $rendered = view('capell::components.page-data')->render();

    expect($rendered)
        ->not->toContain('editable_regions')
        ->not->toContain('edit_url')
        ->not->toContain('capell-authoring')
        ->not->toContain('CapellFrontendAuthoring')
        ->not->toContain('recordKey')
        ->not->toContain('meta.description');
});
