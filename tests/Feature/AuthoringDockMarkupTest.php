<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Config::set('capell-frontend-authoring.enabled', true);
});

function dockFakeAdminAccessChecker(): void
{
    app()->instance(AdminAccessCheckerInterface::class, new readonly class implements AdminAccessCheckerInterface
    {
        public function isAdmin(Authenticatable $user): bool
        {
            return true;
        }
    });
}

function dockAllowFrontendAuthoringEdits(): void
{
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => $ability === 'frontend-authoring.edit' ? true : null);
}

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function dockPostSameOriginBeacon(string $url, array $headers = []): TestResponse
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

/**
 * @template TResponse of \Symfony\Component\HttpFoundation\Response
 *
 * @param  TestResponse<TResponse>  $response
 */
function dockScriptFrom(TestResponse $response): string
{
    $script = $response->json('scripts.0');

    return is_string($script) ? $script : '';
}

function dockSetUpSiteAndPage(): PageUrl
{
    $site = Site::factory()->create();
    $language = Language::factory()->create();
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();

    return PageUrl::factory()->for($site)->for($language)->page($page)->create();
}

it('renders exactly one always-visible edit page control and one details disclosure control', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect(substr_count($script, "className = 'capell-authoring-dock__edit'"))->toBe(1)
        ->and(substr_count($script, "className = 'capell-authoring-dock__details'"))->toBe(1)
        ->and($script)->toContain("editButton.setAttribute('aria-pressed', 'false')")
        ->and($script)->toContain('Edit page');
});

it('starts the metadata disclosure panel collapsed and wires aria-expanded/aria-controls', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain("panel.id = 'capell-authoring-dock-panel'")
        ->toContain('panel.hidden = true')
        ->toContain("detailsButton.setAttribute('aria-controls', 'capell-authoring-dock-panel')")
        ->toContain("detailsButton.setAttribute('aria-expanded', 'false')");
});

it('shows a zero editable area count without hiding the edit page control', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    // No Translation is attached, so EditableRegionRegistry::regionsFor() returns [].
    $pageUrl = dockSetUpSiteAndPage();

    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain('CapellFrontendAuthoring.renderRegions([])')
        ->toContain('Edit page')
        ->toContain("className = 'capell-authoring-dock__edit'");
});

it('exposes many editable regions through the same single dock control', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
    SiteDomain::factory()->for($site)->for($language)->create();
    $page = Page::factory()->site($site)->create();
    Translation::factory()->translatable($page)->language($language)->create([
        'title' => 'Many regions page',
        'content' => '<p>Body</p>',
        'meta' => ['description' => 'Description'],
    ]);
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect(substr_count($script, "className = 'capell-authoring-dock__edit'"))->toBe(1)
        ->and($script)->toContain('Page title')
        ->and($script)->toContain('Page content')
        ->and($script)->toContain('Page description');
});

it('reports the not-cached status distinctly from the cached status', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();

    expect(CachedModelUrl::query()->where('url_hash', CachedModelUrl::hashUrl($pageUrl->full_url))->exists())->toBeFalse();

    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain('Not cached')
        ->toContain('bannerContext.html_cached ? labels.cached : labels.notCached');
});

it('truncates long page titles visually while keeping the full title available to assistive tech', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
    SiteDomain::factory()->for($site)->for($language)->create();
    $longTitle = str_repeat('Quarterly investor relations and governance briefing ', 4);
    $page = Page::factory()->site($site)->create(['name' => $longTitle]);
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create();

    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain($longTitle)
        ->toContain('text-overflow: ellipsis')
        ->toContain("detailsButton.setAttribute('title', bannerContext.page)")
        ->toContain('labels.pageDetails}: ${bannerContext.page}');
});

it('coexists with fixed bottom bars by computing an obstruction-aware offset instead of padding the page body', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain('function computeBottomObstructionHeight')
        ->toContain("style.position !== 'fixed' && style.position !== 'sticky'")
        ->toContain('--capell-authoring-bottom-offset')
        ->not->toContain('body.style.paddingBottom')
        ->not->toContain('originalBodyPaddingBottom');
});

it('respects prefers-reduced-motion for dock and control transitions', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)->toContain('@media (prefers-reduced-motion: reduce)');
});

it('positions the dock using safe-area insets on every axis it occupies', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain('env(safe-area-inset-right)')
        ->toContain('env(safe-area-inset-bottom)');
});

it('only enables tab focus for region controls while edit mode is active', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    dockFakeAdminAccessChecker();
    dockAllowFrontendAuthoringEdits();

    $pageUrl = dockSetUpSiteAndPage();
    $response = dockPostSameOriginBeacon($pageUrl->full_url);
    $script = dockScriptFrom($response);

    expect($script)
        ->toContain('function setControlsEnabled(enabled)')
        ->toContain('button.tabIndex = enabled ? 0 : -1')
        ->toContain('function positionControl(control, occupied)')
        ->toContain('positionControl(control, occupied);')
        ->toContain('control.hidden = true');
});
