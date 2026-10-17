<?php

declare(strict_types=1);

use Capell\Core\Actions\VisitUrlAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Actions\ClearAffectedCachedUrlsAction;
use Capell\FrontendAuthoring\Actions\CollectAffectedCachedUrlsAction;
use Capell\FrontendAuthoring\Actions\UpdateEditableRegionAction;
use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Capell\FrontendAuthoring\Enums\EditableRegionSurface;
use Capell\FrontendAuthoring\Http\Controllers\EditRegionController;
use Capell\FrontendAuthoring\Support\EditableRegionFieldVersion;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Capell\HtmlCache\Actions\PurgeEdgeCacheAction;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\PublishingStudio\Bridges\PublishingStudioEditableRegionApprovalWorkflow;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Config::set('capell-frontend-authoring.enabled', true);
    Config::set('capell-frontend-authoring.workflow.require_approval', false);
    Config::set('capell-admin.auto_refresh_cache', false);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
    app()->singleton(EditableRegionApprovalWorkflow::class, PublishingStudioEditableRegionApprovalWorkflow::class);
});

function bindEditableRegionAdminAccess(bool $isAdmin): void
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

function editableRegionCachePathFromUrl(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH);

    if (! is_string($path) || $path === '') {
        return '/';
    }

    return '/' . ltrim($path, '/');
}

function editableRegionModelKey(Model $model): int
{
    $key = $model->getKey();

    if (is_int($key)) {
        return $key;
    }

    return is_string($key) && ctype_digit($key) ? (int) $key : 0;
}

/**
 * @param  array<array-key, mixed>  $attributes
 */
function createEditableRegionTranslation(array $attributes = []): Translation
{
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
    SiteDomain::factory()
        ->for($site)
        ->for($language)
        ->create([
            'scheme' => 'https',
            'domain' => 'editable-region-' . $site->getKey() . '.test',
            'path' => null,
            'status' => true,
        ]);
    $page = Page::factory()->site($site)->create();

    $translation = Translation::factory()
        ->translatable($page)
        ->language($language)
        ->create([
            'title' => 'Original title',
            'content' => '<p>Original content</p>',
            'meta' => ['description' => 'Original description', 'seo' => ['description' => 'Original description']],
            ...$attributes,
        ]);
    PageUrl::factory()
        ->site($site)
        ->language($language)
        ->page($page)
        ->create(['url' => '/current']);

    return $translation;
}

function editableRegionPayload(Translation $translation, string $field = 'title'): EditableRegionPayloadData
{
    $page = $translation->translatable;
    assert($page instanceof Page);

    $pageUrl = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->firstOrFail();

    $page->setRelation('translation', $translation);
    $pageUrl->setRelation('pageable', $page);

    return new EditableRegionPayloadData(
        model: Translation::class,
        recordKey: editableRegionModelKey($translation),
        field: $field,
        label: $field === 'content' ? 'Page content' : ($field === 'title' ? 'Page title' : 'Page description'),
        type: match ($field) {
            'content' => EditableRegionInputType::Html,
            'title' => EditableRegionInputType::Text,
            default => EditableRegionInputType::Textarea,
        },
        selector: $field === 'content'
            ? config('capell-frontend-authoring.selectors.page_content', '#main .content-component:first-of-type')
            : config('capell-frontend-authoring.selectors.page_title', '#main h1:first-of-type'),
        currentUrl: $pageUrl->full_url,
        pageUrlId: editableRegionModelKey($pageUrl),
        siteId: $pageUrl->site_id,
        languageId: $pageUrl->language_id,
        regionKey: match ($field) {
            'title' => 'page.title',
            'content' => 'page.content',
            'meta.description' => 'page.meta.description',
            default => 'test.' . $field,
        },
        fieldVersion: (new EditableRegionFieldVersion)->forField($translation, $field),
    );
}

function allowEditableRegionEdits(): void
{
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => $ability === 'frontend-authoring.edit' ? true : null);
}

it('collects affected cached urls for the edited model record', function (): void {
    $translation = createEditableRegionTranslation();
    $otherTranslation = createEditableRegionTranslation();

    CachedModelUrl::query()->create([
        'url' => 'https://example.test/current',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/current'),
        'path' => '/current',
        'cacheable_type' => $translation->getMorphClass(),
        'cacheable_id' => $translation->getKey(),
    ]);
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/duplicate',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/duplicate'),
        'path' => '/duplicate',
        'cacheable_type' => $translation->getMorphClass(),
        'cacheable_id' => $translation->getKey(),
    ]);
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/other',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/other'),
        'path' => '/other',
        'cacheable_type' => $otherTranslation->getMorphClass(),
        'cacheable_id' => $otherTranslation->getKey(),
    ]);

    expect(CollectAffectedCachedUrlsAction::run($translation))->toBe([
        'https://example.test/current',
        'https://example.test/duplicate',
    ]);
});

it('clears affected cached urls and removes the edited model from the cache index', function (): void {
    Storage::fake('page_cache');

    $translation = createEditableRegionTranslation();
    $language = Language::factory()->create();
    $site = Site::factory()->hasSiteDomains()->create();
    $siteDomain = SiteDomain::factory()
        ->for($site)
        ->for($language)
        ->create([
            'scheme' => 'https',
            'domain' => 'editable-region-cache-' . $site->getKey() . '.test',
            'path' => null,
            'status' => true,
        ]);
    $url = 'https://' . $siteDomain->domain . '/edited';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/edited', $siteDomain);

    Storage::disk('page_cache')->put($cachePath, 'cached html');
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/edited',
        'site_domain_id' => $siteDomain->getKey(),
        'cacheable_type' => $translation->getMorphClass(),
        'cacheable_id' => $translation->getKey(),
    ]);
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/edited',
        'site_domain_id' => $siteDomain->getKey(),
        'cacheable_type' => (new Page)->getMorphClass(),
        'cacheable_id' => 123,
    ]);
    $cleared = ClearAffectedCachedUrlsAction::run(
        $translation,
        [$url, 'https://missing.test/edited'],
        'https://' . $siteDomain->domain . '/other',
    );

    expect($cleared)->toBe(1)
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', 'https://missing.test/edited')->exists())->toBeFalse();
});

it('clears unresolved inline edit tracking while preserving unattributable artefacts', function (): void {
    Storage::fake('page_cache');
    $translation = createEditableRegionTranslation();
    $url = 'https://missing.test/edited';
    $cachePath = 'https.missing.test/edited.html';
    Storage::disk('page_cache')->put($cachePath, 'old cached page');
    $cachedUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/edited',
        'cacheable_type' => $translation->getMorphClass(),
        'cacheable_id' => $translation->getKey(),
    ]);
    Queue::fake();

    expect(ClearAffectedCachedUrlsAction::run($translation, [$url], $url))->toBe(0);

    expect($cachedUrl->fresh())->toBeNull()
        ->and(Storage::disk('page_cache')->get($cachePath))->toBe('old cached page');
    PurgeEdgeCacheAction::assertPushed();
});

it('preserves neighbouring site caches when inline invalidation clears a historical owner', function (): void {
    Storage::fake('page_cache');
    $translation = createEditableRegionTranslation();
    $historical = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'historical-edit.test', 'path' => null]);
    $current = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'current-edit.test', 'path' => null]);
    $url = 'https://current-edit.test/edited';
    $resolver = resolve(HtmlCachePathResolver::class);
    $historicalPath = $resolver->pathForRequestUrl($url, $historical);
    $neighbourPath = $resolver->pathForRequestUrl($url, $current);
    Storage::disk('page_cache')->put($historicalPath, 'historical html');
    Storage::disk('page_cache')->put($neighbourPath, 'neighbour html');
    $target = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/edited',
        'site_id' => $historical->site_id,
        'site_domain_id' => $historical->getKey(),
        'cacheable_type' => $translation->getMorphClass(),
        'cacheable_id' => $translation->getKey(),
    ]);
    $neighbour = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/edited',
        'site_id' => $current->site_id,
        'site_domain_id' => $current->getKey(),
        'cacheable_type' => (new Page)->getMorphClass(),
        'cacheable_id' => 123,
    ]);

    expect(ClearAffectedCachedUrlsAction::run($translation, [$url], 'https://current-edit.test/other'))->toBe(1)
        ->and($target->fresh())->toBeNull()
        ->and(Storage::disk('page_cache')->exists($historicalPath))->toBeFalse()
        ->and($neighbour->fresh())->not->toBeNull()
        ->and(Storage::disk('page_cache')->get($neighbourPath))->toBe('neighbour html');
});

it('updates allowed editable region fields and rejects unknown fields', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();

    $titleResult = UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Updated title', $user);
    $metaResult = UpdateEditableRegionAction::run(editableRegionPayload($translation, 'meta.description'), 'Updated description', $user);

    $translation->refresh();

    expect($titleResult)->toMatchArray(['cleared' => 0, 'urls' => [], 'status' => 'published', 'redirect_url' => null])
        ->and($metaResult)->toMatchArray(['cleared' => 0, 'urls' => [], 'status' => 'published', 'redirect_url' => null])
        ->and($translation->title)->toBe('Updated title')
        ->and($translation->meta)->toHaveKey('description', 'Updated description');

    expect(fn (): array => UpdateEditableRegionAction::run(editableRegionPayload($translation, 'admin.hidden'), 'Nope', $user))
        ->toThrow(HttpException::class);
});

it('rejects a stale same-field edit without replacing the newer value', function (string $field, string $firstValue, string $staleValue): void {
    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();
    $firstPayload = editableRegionPayload($translation, $field);
    $stalePayload = editableRegionPayload($translation, $field);

    UpdateEditableRegionAction::run($firstPayload, $firstValue, $user);

    expect(fn (): array => UpdateEditableRegionAction::run($stalePayload, $staleValue, $user))
        ->toThrow(HttpException::class, __('capell-frontend-authoring::authoring.edit_conflict'));

    $translation->refresh();

    if ($field === 'title') {
        expect($translation->title)->toBe($firstValue);

        return;
    }

    expect($translation->meta)->toHaveKey('description', $firstValue);
})->with([
    'direct title attribute' => ['title', 'First saved title', 'Stale title'],
    'nested metadata field' => ['meta.description', 'First saved description', 'Stale description'],
]);

it('rejects a stale same-field edit after the value changes away and back', function (string $field, string $intermediateValue, string $originalValue, string $staleValue): void {
    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();
    $stalePayload = editableRegionPayload($translation, $field);

    UpdateEditableRegionAction::run(editableRegionPayload($translation, $field), $intermediateValue, $user);

    $translation->refresh();
    UpdateEditableRegionAction::run(editableRegionPayload($translation, $field), $originalValue, $user);

    expect(DB::table('frontend_authoring_field_revisions')->where('field', $field)->value('revision'))
        ->toBe(2);

    expect(fn (): array => UpdateEditableRegionAction::run($stalePayload, $staleValue, $user))
        ->toThrow(HttpException::class, __('capell-frontend-authoring::authoring.edit_conflict'));
})->with([
    'direct title attribute' => ['title', 'Intermediate title', 'Original title', 'Stale title'],
    'nested metadata field' => ['meta.description', 'Intermediate description', 'Original description', 'Stale description'],
]);

it('preserves independently edited metadata keys from stale payloads', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();

    app()->bind('frontend-authoring-test.concurrent-meta-region', fn (): callable => fn (): array => [
        editableRegionPayload($translation, 'meta.seo.description'),
    ]);
    app()->tag('frontend-authoring-test.concurrent-meta-region', 'capell-frontend-authoring:editable-regions');

    $descriptionPayload = editableRegionPayload($translation, 'meta.description');
    $seoPayload = editableRegionPayload($translation, 'meta.seo.description');

    UpdateEditableRegionAction::run($descriptionPayload, 'First editor description', $user);
    UpdateEditableRegionAction::run($seoPayload, 'Second editor SEO description', $user);

    expect($translation->refresh()->meta)->toMatchArray([
        'description' => 'First editor description',
        'seo' => ['description' => 'Second editor SEO description'],
    ]);
});

it('saves text rich html and meta edits while clearing every affected cached page', function (string $field, string $value, Closure $assertSaved): void {
    Storage::fake('page_cache');

    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();
    $page = $translation->translatable;
    assert($page instanceof Page);

    $pageUrl = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->firstOrFail();
    $siteDomain = SiteDomain::query()
        ->where('site_id', $pageUrl->site_id)
        ->where('language_id', $pageUrl->language_id)
        ->firstOrFail();
    $pathResolver = resolve(HtmlCachePathResolver::class);

    $touchedUrls = [
        $pageUrl->full_url,
        'https://' . $siteDomain->domain . '/also-uses-this-copy',
    ];

    $visit = Mockery::mock(VisitUrlAction::class)->makePartial();
    $visit->shouldReceive('handle')->once()->with($pageUrl->full_url);
    app()->instance(VisitUrlAction::class, $visit);

    foreach ($touchedUrls as $url) {
        $path = editableRegionCachePathFromUrl($url);
        $cachePath = $pathResolver->pathForUrl($path, $siteDomain);

        Storage::disk('page_cache')->put($cachePath, 'stale cached html');

        CachedModelUrl::query()->create([
            'url' => $url,
            'url_hash' => CachedModelUrl::hashUrl($url),
            'path' => $path,
            'site_id' => $siteDomain->site_id,
            'site_domain_id' => $siteDomain->getKey(),
            'language_id' => $siteDomain->language_id,
            'cacheable_type' => $translation->getMorphClass(),
            'cacheable_id' => $translation->getKey(),
        ]);
    }

    $result = UpdateEditableRegionAction::run(editableRegionPayload($translation, $field), $value, $user);

    $translation->refresh();
    $assertSaved($translation);

    expect($result)->toMatchArray([
        'cleared' => 2,
        'urls' => $touchedUrls,
        'status' => 'published',
        'redirect_url' => null,
    ]);

    foreach ($touchedUrls as $url) {
        $path = editableRegionCachePathFromUrl($url);
        $cachePath = $pathResolver->pathForUrl($path, $siteDomain);

        expect(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
            ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
    }
})->with([
    'plain text title' => [
        'title',
        'User tested title',
        function (Translation $translation): void {
            expect($translation->title)->toBe('User tested title');
        },
    ],
    'rich html content' => [
        'content',
        '<h2>User tested heading</h2><p><strong>Rich</strong> body copy.</p>',
        function (Translation $translation): void {
            expect($translation->content)->toBe('<h2>User tested heading</h2><p><strong>Rich</strong> body copy.</p>');
        },
    ],
    'meta description' => [
        'meta.description',
        'User tested SEO description',
        function (Translation $translation): void {
            expect($translation->meta)->toHaveKey('description', 'User tested SEO description');
        },
    ],
]);

it('stores admin-authored content html exactly according to the trusted admin policy', function (): void {
    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();
    $html = '<section data-test="trusted"><script>window.__adminHtml = true;</script><p>Admin-authored HTML</p></section>';

    UpdateEditableRegionAction::run(editableRegionPayload($translation, 'content'), $html, $user);

    expect($translation->refresh()->content)->toBe($html)
        ->and(config('capell-frontend-authoring.html_policy'))->toBe('trusted_admin_raw');
});

it('saves inline edits into an approval workspace and returns a preview redirect when approval is required', function (): void {
    Config::set('capell-frontend-authoring.workflow.require_approval', true);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
    ensureEditableRegionWorkflowTables();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Translation::class);

    $user = User::factory()->create();
    actingAs($user);
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => in_array($ability, ['frontend-authoring.edit', 'preview', 'view'], true) ? true : null);
    Route::get('/workflow-preview-stub', fn (): string => 'preview')->name('capell-frontend.home');

    $translation = createEditableRegionTranslation();

    $result = UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Draft title', $user);

    $translation->refresh();
    $workspace = Workspace::query()->firstOrFail();
    $draftTranslation = Translation::query()
        ->withoutGlobalScopes()
        ->where('workspace_id', $workspace->getKey())
        ->firstOrFail();

    expect($result['status'])->toBe('pending_approval')
        ->and($result['cleared'])->toBe(0)
        ->and($result['redirect_url'])->toContain('__workspace=')
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($translation->title)->toBe('Original title')
        ->and($draftTranslation->title)->toBe('Draft title');
});

it('does not dispatch approval state side effects when the inline edit transaction rolls back', function (): void {
    Config::set('capell-frontend-authoring.workflow.require_approval', true);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
    ensureEditableRegionWorkflowTables();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Translation::class);
    Event::fake([WorkspaceStateChanged::class]);

    $user = User::factory()->create();
    actingAs($user);
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => in_array($ability, ['frontend-authoring.edit', 'preview', 'view'], true) ? true : null);
    Route::get('/workflow-preview-stub', fn (): string => 'preview')->name('capell-frontend.home');

    $translation = createEditableRegionTranslation();

    Schema::drop('preview_links');

    expect(fn (): array => UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Draft title', $user))
        ->toThrow(QueryException::class);

    Event::assertNotDispatched(WorkspaceStateChanged::class);

    expect(class_implements(WorkspaceStateChanged::class))
        ->toContain(ShouldDispatchAfterCommit::class);
});

it('uses the supplied actor for approval workflow ownership and preview metadata', function (): void {
    Config::set('capell-frontend-authoring.workflow.require_approval', true);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
    ensureEditableRegionWorkflowTables();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Translation::class);

    $ambientUser = User::factory()->create();
    $actor = User::factory()->create();
    actingAs($ambientUser);
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => in_array($ability, ['frontend-authoring.edit', 'preview', 'view'], true) ? true : null);
    Route::get('/workflow-preview-stub', fn (): string => 'preview')->name('capell-frontend.home');

    $translation = createEditableRegionTranslation();

    UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Actor-owned draft title', $actor);

    $workspace = Workspace::query()->firstOrFail();
    $approval = $workspace->approvals()->firstOrFail();
    $previewLink = PreviewLink::query()->where('workspace_id', $workspace->getKey())->firstOrFail();

    expect($workspace->created_by)->toBe($actor->getKey())
        ->and($approval->actionable_id)->toBe($actor->getKey())
        ->and($previewLink->issued_by_id)->toBe($actor->getKey())
        ->and($ambientUser->is(auth()->user()))->toBeTrue();
});

it('rejects approval workspace saves when publishing studio is unavailable', function (): void {
    Config::set('capell-frontend-authoring.workflow.require_approval', true);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName, false);
    ensureEditableRegionWorkflowTables();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Translation::class);

    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();

    $translation = createEditableRegionTranslation();

    try {
        UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Draft title', $user);
    } catch (HttpException $httpException) {
        expect($httpException->getStatusCode())->toBe(409);
        $translation->refresh();

        expect($translation->title)->toBe('Original title')
            ->and(Workspace::query()->count())->toBe(0);

        return;
    }

    throw new RuntimeException('Expected publishing studio unavailable saves to abort with HTTP 409.');
});

it('surfaces publishing studio approval failures instead of forcing an in review fallback', function (): void {
    Config::set('capell-frontend-authoring.workflow.require_approval', true);
    CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
    ensureEditableRegionWorkflowTables(includeApprovalTable: false);
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(Translation::class);

    $user = User::factory()->create();
    actingAs($user);
    allowEditableRegionEdits();
    Route::get('/workflow-preview-stub', fn (): string => 'preview')->name('capell-frontend.home');

    $translation = createEditableRegionTranslation();

    expect(fn (): array => UpdateEditableRegionAction::run(editableRegionPayload($translation, 'title'), 'Draft title', $user))
        ->toThrow(QueryException::class);

    expect(DB::table('preview_links')->count())->toBe(0);
});

function ensureEditableRegionWorkflowTables(bool $includeApprovalTable = true): void
{
    Relation::morphMap([
        'workspace' => Workspace::class,
        'user' => User::class,
        'translation' => Translation::class,
    ]);

    if (! Schema::hasColumn('translations', 'workspace_id')) {
        DB::statement('DROP INDEX IF EXISTS translations_key_unique');
        DB::statement('DROP INDEX IF EXISTS translations_language_id_translatable_type_translatable_id_unique');

        Schema::table('translations', function (Blueprint $table): void {
            $table->unsignedBigInteger('workspace_id')->default(0)->index();
            $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
            $table->unique(['language_id', 'translatable_type', 'translatable_id', 'workspace_id'], 'translations_identity_workspace_unique');
        });
    }

    if (! Schema::hasTable('workspaces')) {
        Schema::create('workspaces', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('description')->nullable();
            $table->string('color')->nullable();
            $table->string('status')->default('open');
            $table->string('kind')->default('manual');
            $table->unsignedBigInteger('base_version_id')->nullable();
            $table->unsignedBigInteger('cloned_from_id')->nullable();
            $table->json('settings')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('publish_at')->nullable();
            $table->timestamp('unpublish_at')->nullable();
            $table->timestamp('embargo_until')->nullable();
            $table->timestamp('review_reminder_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    if (! Schema::hasTable('versions')) {
        Schema::create('versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->unsignedInteger('number')->default(1);
            $table->string('name')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_live')->default(false);
            $table->json('manifest')->nullable();
            $table->unsignedBigInteger('source_workspace_id')->nullable();
            $table->unsignedBigInteger('rollback_of_version_id')->nullable();
            $table->nullableMorphs('published_by');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    if ($includeApprovalTable && ! Schema::hasTable('workspace_approvals')) {
        Schema::create('workspace_approvals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->nullableMorphs('actionable');
            $table->unsignedInteger('level')->default(1);
            $table->string('action');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    if (! Schema::hasTable('preview_links')) {
        Schema::create('preview_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('token')->unique();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->nullableMorphs('issued_by');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_accessed_at')->nullable();
            $table->unsignedInteger('access_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }
}

it('encodes signed region payloads and rejects tampered payloads', function (): void {
    $translation = createEditableRegionTranslation();
    $signer = resolve(EditableRegionSigner::class);
    $payload = editableRegionPayload($translation, 'content');
    $encodedPayload = $signer->encode($payload);

    expect($signer->decode($encodedPayload)->toArray())->toBe($payload->toArray());

    $decodedJson = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
    expect($decodedJson)->toBeString();

    $decodedPayload = json_decode((string) $decodedJson, associative: true, flags: JSON_THROW_ON_ERROR);
    $decodedPayload['data']['field'] = 'title';
    $tamperedPayload = rtrim(strtr(base64_encode(json_encode($decodedPayload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    expect(fn (): EditableRegionPayloadData => $signer->decode($tamperedPayload))
        ->toThrow(HttpException::class);
});

it('protects the edit region route with authentication admin access and signed urls', function (): void {
    $translation = createEditableRegionTranslation();
    $signer = resolve(EditableRegionSigner::class);
    $signedUrl = $signer->signedEditUrl(editableRegionPayload($translation));

    getJson($signedUrl)->assertUnauthorized();

    $user = User::factory()->create();
    actingAs($user);

    bindEditableRegionAdminAccess(false);
    get($signedUrl)->assertForbidden();

    bindEditableRegionAdminAccess(true);
    allowEditableRegionEdits();

    $response = get($signedUrl);

    $response
        ->assertOk()
        ->assertSee('capell-authoring-editor-shell')
        ->assertSee("[x-cloak='']", false)
        ->assertSee('capell-authoring:editor-loaded')
        ->assertSee('Page title');

    $response
        ->assertElementExists('html.fi[lang="en"]')
        ->assertElementExists('[wire\:snapshot]');

    $encodedPayload = $signer->encode(editableRegionPayload($translation));
    $request = Request::create('/authoring/regions/' . $encodedPayload);
    $request->setUserResolver(fn (): User => $user);

    $view = resolve(EditRegionController::class)->__invoke($request, $encodedPayload);
    $this->assertInstanceOf(View::class, $view);

    expect($view->name())->toBe('capell::editor.region')
        ->and($view->getData())->toHaveKey('payload', $encodedPayload);

    $tamperedUrl = str_replace('signature=', 'signature=invalid', $signedUrl);
    getJson($tamperedUrl)->assertForbidden();
});

it('renders package media editor regions through the registered media surface', function (): void {
    $translation = createEditableRegionTranslation();
    $page = $translation->translatable;
    assert($page instanceof Page);

    $pageUrl = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->firstOrFail();

    app()->bind('frontend-authoring-test.media-region', fn (): callable => fn (PageUrl $resolvedPageUrl): array => [
        new EditableRegionPayloadData(
            model: Translation::class,
            recordKey: editableRegionModelKey($translation),
            field: 'meta.hero_image',
            label: 'Hero image',
            type: EditableRegionInputType::Text,
            selector: '[data-edit-hero-image]',
            currentUrl: $resolvedPageUrl->full_url,
            pageUrlId: editableRegionModelKey($resolvedPageUrl),
            siteId: $resolvedPageUrl->site_id,
            languageId: $resolvedPageUrl->language_id,
            regionKey: 'test.hero-image',
            surface: EditableRegionSurface::Media,
            target: 'hero-image',
            description: 'Replace the hero image.',
            context: ['collection' => 'hero'],
        ),
    ]);
    app()->tag('frontend-authoring-test.media-region', 'capell-frontend-authoring:editable-regions');

    $encodedPayload = resolve(EditableRegionSigner::class)->encode(
        new EditableRegionPayloadData(
            model: Translation::class,
            recordKey: editableRegionModelKey($translation),
            field: 'meta.hero_image',
            label: 'Hero image',
            type: EditableRegionInputType::Text,
            selector: '[data-edit-hero-image]',
            currentUrl: $pageUrl->full_url,
            pageUrlId: editableRegionModelKey($pageUrl),
            siteId: $pageUrl->site_id,
            languageId: $pageUrl->language_id,
            regionKey: 'test.hero-image',
            surface: EditableRegionSurface::Media,
            target: 'hero-image',
            description: 'Replace the hero image.',
            context: ['collection' => 'hero'],
        ),
    );
    $user = User::factory()->create();

    bindEditableRegionAdminAccess(true);
    allowEditableRegionEdits();

    $request = Request::create('/authoring/regions/' . $encodedPayload);
    $request->setUserResolver(fn (): User => $user);

    $view = resolve(EditRegionController::class)->__invoke($request, $encodedPayload);
    $this->assertInstanceOf(View::class, $view);

    expect($view->name())->toBe('capell::editor.region')
        ->and($view->getData())->toMatchArray([
            'payload' => $encodedPayload,
            'title' => 'Hero image',
            'description' => 'Replace the hero image.',
        ]);
});
