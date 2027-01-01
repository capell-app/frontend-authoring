<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Users\ResolveAdminLocaleForUserAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Capell\FrontendAuthoring\Tests\Fixtures\EverybodyMayPublishPolicy;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    Gate::policy(Page::class, EverybodyMayPublishPolicy::class);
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
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => $ability === 'update' ? true : null);

    registerPageEditorRouteForBeaconTests();
}

function registerPageEditorRouteForBeaconTests(): void
{
    // This package's test app has no admin panel, so give the page editor the route name an installed admin uses.
    Route::get('/admin/pages/{record}/edit', fn (): string => '')->name('filament.admin.resources.pages.edit');
    Route::getRoutes()->refreshNameLookups();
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

it('gives staff who can edit the page the editor link for the Edit this page button', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create(['name' => 'Company page']);
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $editPath = parse_url((string) GetEditPageResourceUrlAction::run($page), PHP_URL_PATH);

    $response = postSameOriginBeacon($page->pageUrl->full_url);

    $response->assertOk();

    $linkUrl = $response->json('edit.url');
    assert(is_string($linkUrl));

    expect($editPath)->toBe('/admin/pages/' . $page->getKey() . '/edit')
        ->and(array_keys((array) $response->json()))->toBe(['staff', 'edit'])
        ->and($response->json('staff'))->toBeTrue()
        ->and(parse_url($linkUrl, PHP_URL_PATH))->toBe($editPath)
        ->and($response->json('edit.label'))->toBe('Edit this page');
});

it('takes the address behind Edit this page from the one place that knows which editor a page opens in', function (): void {
    actingAs(User::factory()->create(['name' => 'Test User']));
    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    // The action is final, so a stand-in takes its place in the container.
    app()->instance(ResolvePageEditorProviderAction::class, new class
    {
        /** @return array{url: string, edited: bool} */
        public function handle(Page $page): array
        {
            return ['url' => 'https://example.com/admin/page-details', 'edited' => false];
        }
    });

    expect(postSameOriginBeacon($page->pageUrl->full_url)->assertOk()->json('edit.url'))->toBe('https://example.com/admin/page-details');
});

it('names the button in the language the person chose for the admin', function (): void {
    actingAs(User::factory()->create(['name' => 'Test User']));
    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    // The action is final, so a stand-in takes its place in the container.
    app()->instance(ResolveAdminLocaleForUserAction::class, new class
    {
        public function handle(): string
        {
            return 'de';
        }
    });

    expect(postSameOriginBeacon($page->pageUrl->full_url)->assertOk()->json('edit.label'))->toBe('Diese Seite bearbeiten');
});

it('tells staff who cannot edit that page to keep asking but gives them no button', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    // The editor route exists, so only the update check can leave the button out.
    registerPageEditorRouteForBeaconTests();
    Gate::before(fn (Authenticatable $actor, string $ability): ?bool => $ability === 'update' ? false : null);

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    PageUrl::factory()->for($site)->for($language)->page($page)->create();

    expect((string) GetEditPageResourceUrlAction::run($page))->not->toBe('');

    postSameOriginBeacon($page->pageUrl->full_url)
        ->assertOk()
        ->assertExactJson(['staff' => true]);
});

it('keeps the editor beacon inside a bounded query budget', function (): void {
    $user = User::factory()->create(['name' => 'Test User']);
    actingAs($user);

    fakeAdminAccessChecker();
    allowFrontendAuthoringEditsForBeaconTests();

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create(['name' => 'Budget page']);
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

    expect($queryCount)->toBeLessThanOrEqual(14)
        ->and($response->json('edit.url'))->toBeString()->not->toBe('');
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
