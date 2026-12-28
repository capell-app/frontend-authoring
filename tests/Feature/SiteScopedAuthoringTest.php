<?php

declare(strict_types=1);

use Capell\Admin\Providers\AdminServiceProvider as CapellAdminServiceProvider;
use Capell\Core\Actions\LoadSiteDomainFromUrlAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\FrontendAuthoring\Actions\BuildEditableRegionManifestAction;
use Capell\FrontendAuthoring\Actions\ValidateEditableRegionPayloadAction;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionSurface;
use Capell\FrontendAuthoring\Livewire\EditRegionField;
use Capell\FrontendAuthoring\Support\EditableRegionRegistry;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Capell\FrontendAuthoring\Tests\Fixtures\UsesSiteScopedAuthoringSchema;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\ManifestProviders;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(UsesSiteScopedAuthoringSchema::class);

beforeEach(function (): void {
    CapellCore::forcePackageInstalled(CapellAdminServiceProvider::$packageName);
    // The application has booted by now. Register the admin package the way the installer does, which is the one
    // late registration its provider allows (never under Octane or while a Livewire update may be served).
    resolve(PackageSurfaceRegistrar::class)->duringPackageInstallation(
        fn (): ServiceProvider => app()->register(CapellAdminServiceProvider::class),
    );
    CapellCore::forcePackageInstalled(LayoutBuilderServiceProvider::$packageName);
    foreach (ManifestProviders::for('layout-builder') as $provider) {
        app()->register($provider);
    }

    resolve(InstalledRuntimeLifecycle::class)->refresh(LayoutBuilderServiceProvider::$packageName);

    config(['permission.teams' => true, 'capell-frontend-authoring.enabled' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    app()->instance(AdminAccessCheckerInterface::class, new class implements AdminAccessCheckerInterface
    {
        #[Override]
        public function isAdmin(Authenticatable $user): bool
        {
            return $user instanceof User && ($user->isGlobalAdmin() || $user->hasRole(['editor', 'administrator']));
        }
    });
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function siteScopedAuthoringPage(string $domain, ?Site $site = null, string $path = '/current'): PageUrl
{
    $language = $site->language ?? Language::factory()->create();

    if (! $site instanceof Site) {
        $site = Site::factory()->create(['language_id' => $language->getKey()]);
        SiteDomain::factory()->for($site)->for($language)->create([
            'scheme' => 'https', 'domain' => $domain, 'path' => null, 'status' => true, 'default' => true,
        ]);
    }

    $page = Page::factory()->site($site)->create();
    $translation = Translation::factory()->translatable($page)->language($language)->create([
        'title' => 'Original title ' . $page->getKey(), 'content' => '<p>Original content</p>', 'meta' => ['description' => 'Description'],
    ]);
    $page->setRelation('translation', $translation);

    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create(['url' => $path]);
    $pageUrl->setRelation('pageable', $page);

    return $pageUrl;
}

function siteScopedAuthoringRole(string $name, bool $canEdit = true): Role
{
    $role = Role::findOrCreate($name, 'web');
    throw_unless($role instanceof Role, RuntimeException::class, 'Expected an authoring role model.');

    if ($canEdit) {
        $role->givePermissionTo(Permission::findOrCreate('frontend-authoring.edit', 'web'));
    }

    return $role;
}

/**
 * The regions the signed-in user may edit on the page at this URL, resolved the way the
 * live site resolves a page: by its domain, inside that site's permission team. The live
 * beacon no longer sends regions (it only gives the Edit this page link), but the signed
 * region editor still serves them until it is removed.
 *
 * @param  array<string, int|string>  $additionalPayload  ignored: the site always comes from the URL
 * @return array<string, array<string, mixed>>
 */
function siteScopedAuthoringBeaconRegions(string $url, array $additionalPayload = []): array
{
    $user = auth()->user();
    $resolved = LoadSiteDomainFromUrlAction::run($url, sites: SiteLoader::getSites());

    if (! $user instanceof Authenticatable || ! is_array($resolved)) {
        return [];
    }

    [$siteDomain, $path] = $resolved;
    $pageUrl = PageUrl::query()
        ->where('site_id', $siteDomain->site_id)
        ->where('language_id', $siteDomain->language_id)
        ->where('url', $path)
        ->enabled()
        ->first();

    if (! $pageUrl instanceof PageUrl) {
        return [];
    }

    $origin = parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
    $build = function () use ($origin, $pageUrl, $user): array {
        // Signed links are minted for the domain the page was opened on, as in a live request.
        URL::forceRootUrl($origin);

        try {
            return BuildEditableRegionManifestAction::run($pageUrl, $user);
        } finally {
            URL::forceRootUrl(null);
        }
    };
    $manifest = config('permission.teams')
        ? PermissionTeamContext::run(SiteAccess::forActor($user)->isGlobal() ? null : $siteDomain->site_id, $build, $user instanceof Model ? $user : null)
        : $build();

    $regions = [];

    foreach (capell_string_keyed_array($manifest) as $id => $region) {
        throw_unless(is_array($region), RuntimeException::class, 'Expected an editable region object.');
        $regions[$id] = capell_string_keyed_array($region);
    }

    return $regions;
}

/** @param array<string, mixed> $region */
function siteScopedAuthoringEditUrl(array $region): string
{
    $url = $region['edit_url'] ?? null;
    throw_unless(is_string($url), RuntimeException::class, 'Expected a signed editable region URL.');

    return $url;
}

/** @param array<string, mixed> $region */
function siteScopedAuthoringPayload(array $region): EditableRegionPayloadData
{
    $path = parse_url(siteScopedAuthoringEditUrl($region), PHP_URL_PATH);
    throw_unless(is_string($path), RuntimeException::class, 'Expected an editable region URL path.');

    return resolve(EditableRegionSigner::class)->decode(basename($path));
}

it('returns only the resolved site regions to a site-scoped editor and restores the previous team', function (?int $previousTeam): void {
    $own = siteScopedAuthoringPage('own-authoring.test');
    $other = siteScopedAuthoringPage('other-authoring.test');
    $user = User::factory()->create();
    $user->assignRoleForSite($own->site, siteScopedAuthoringRole('editor'));
    $user->assignRoleForSite($other->site, siteScopedAuthoringRole('administrator', false));
    actingAs($user);
    $team = $previousTeam === null ? null : $other->site_id;
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($team);
    $user->load('roles', 'permissions');

    $regions = siteScopedAuthoringBeaconRegions('https://own-authoring.test/current');

    expect($regions)->toHaveCount(4)
        ->and(siteScopedAuthoringBeaconRegions('https://other-authoring.test/current'))->toBe([])
        ->and(siteScopedAuthoringBeaconRegions('https://own-authoring.test/current'))->toHaveCount(4)
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($team)
        ->and($user->relationLoaded('roles'))->toBeFalse()
        ->and($user->relationLoaded('permissions'))->toBeFalse();

    foreach ($regions as $region) {
        $payload = siteScopedAuthoringPayload($region);
        expect($payload->siteId)->toBe($own->site_id);
    }
})->with(['no active team' => [null], 'another active team' => [1]]);

it('uses the resolved page site instead of a client-supplied site id and denies an editor with no role', function (): void {
    $own = siteScopedAuthoringPage('server-resolved-authoring.test');
    $other = siteScopedAuthoringPage('client-selected-authoring.test');
    $editor = User::factory()->create();
    $editor->assignRoleForSite($own->site, siteScopedAuthoringRole('editor'));
    actingAs($editor);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($other->site_id);

    $regions = siteScopedAuthoringBeaconRegions('https://server-resolved-authoring.test/current', [
        'site_id' => $other->site_id,
    ]);

    expect($regions)->toHaveCount(4)
        ->and(array_map(
            fn (array $region): int => siteScopedAuthoringPayload($region)->siteId,
            array_values($regions),
        ))->each->toBe($own->site_id)
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($other->site_id);

    $unassigned = User::factory()->create();
    actingAs($unassigned);

    expect(siteScopedAuthoringBeaconRegions('https://server-resolved-authoring.test/current'))->toBe([])
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($other->site_id);
});

it('returns regions from every site to a global editor with teams enabled', function (): void {
    siteScopedAuthoringPage('global-first.test');
    $second = siteScopedAuthoringPage('global-second.test');
    $user = User::factory()->create();
    $user->assignRole(siteScopedAuthoringRole('super_admin'));
    actingAs($user);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($second->site_id);

    expect(siteScopedAuthoringBeaconRegions('https://global-first.test/current'))->toHaveCount(4)
        ->and(siteScopedAuthoringBeaconRegions('https://global-second.test/current'))->toHaveCount(4)
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($second->site_id);
});

it('scopes direct manifest building and payload validation to the persisted page site', function (): void {
    $own = siteScopedAuthoringPage('direct-own.test');
    $other = siteScopedAuthoringPage('direct-other.test');
    $user = User::factory()->create();
    $user->assignRoleForSite($own->site, siteScopedAuthoringRole('editor'));
    $user->assignRoleForSite($other->site, siteScopedAuthoringRole('administrator', false));

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($other->site_id);
    $ownPayload = resolve(EditableRegionRegistry::class)->regionsFor($own)[0];
    $otherPayload = resolve(EditableRegionRegistry::class)->regionsFor($other)[0];

    expect(BuildEditableRegionManifestAction::run($own, $user))->toHaveCount(4)
        ->and(BuildEditableRegionManifestAction::run($other, $user))->toBe([])
        ->and(ValidateEditableRegionPayloadAction::run($ownPayload, $user)->siteId)->toBe($own->site_id)
        ->and(fn (): EditableRegionPayloadData => ValidateEditableRegionPayloadAction::run($otherPayload, $user))->toThrow(HttpException::class)
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($other->site_id);
});

it('preserves global editor access when permission teams are disabled', function (): void {
    config(['permission.teams' => false]);
    resolve(PermissionRegistrar::class)->teams = false;
    siteScopedAuthoringPage('unscoped-first.test');
    siteScopedAuthoringPage('unscoped-second.test');
    $user = User::factory()->create();
    $user->assignRole(siteScopedAuthoringRole('editor'));
    actingAs($user);

    expect(siteScopedAuthoringBeaconRegions('https://unscoped-first.test/current'))->toHaveCount(4)
        ->and(siteScopedAuthoringBeaconRegions('https://unscoped-second.test/current'))->toHaveCount(4);
});

it('authorises signed editor requests and livewire saves in the page site and denies another site', function (): void {
    $own = siteScopedAuthoringPage('editor-own.test');
    $other = siteScopedAuthoringPage('editor-other.test');
    $user = User::factory()->create();
    $user->assignRoleForSite($own->site, siteScopedAuthoringRole('editor')->givePermissionTo(
        // The page is live, so its words are changed by somebody who may publish it.
        Permission::findOrCreate('Update:Page', 'web'),
        Permission::findOrCreate('Publish:Page', 'web'),
    ));
    $user->assignRoleForSite($other->site, siteScopedAuthoringRole('administrator', false));
    actingAs($user);
    $signer = resolve(EditableRegionSigner::class);
    $ownPayload = resolve(EditableRegionRegistry::class)->regionsFor($own)[0];
    $otherPayload = resolve(EditableRegionRegistry::class)->regionsFor($other)[0];
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($other->site_id);
    $user->load('roles', 'permissions');

    get($signer->signedEditUrl($ownPayload))->assertOk();
    get($signer->signedEditUrl($otherPayload))->assertForbidden();

    expect(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($other->site_id);

    Livewire::test(EditRegionField::class, ['payload' => $signer->encode($ownPayload)])
        ->set('data.value', 'Scoped editor title')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('savedStatus', 'published');

    $page = $own->pageable;
    throw_unless($page instanceof Page, RuntimeException::class, 'Expected the editable page.');
    $translation = $page->translation;
    throw_unless($translation instanceof Translation, RuntimeException::class, 'Expected the editable page translation.');

    expect($translation->fresh()?->title)->toBe('Scoped editor title')
        ->and(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($other->site_id);
});

it('opens the returned signed edit URLs on an alias domain when the page URL uses another domain', function (string $canonicalDomain, string $requestDomain): void {
    filament()->registerPanel(Panel::make()->id('authoring-domains')->default()->authGuard('web'));
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    $pageUrl = siteScopedAuthoringPage($canonicalDomain);
    $canonicalSiteDomain = $pageUrl->siteDomain;
    SiteDomain::factory()->for($pageUrl->site)->for($pageUrl->language)->create([
        'scheme' => 'https', 'domain' => $requestDomain, 'path' => null, 'status' => true, 'default' => false,
    ]);
    $pageUrl->setRelation('siteDomain', $canonicalSiteDomain);
    expect($pageUrl->full_url)->toBe('https://' . $canonicalDomain . '/current');

    $user = User::factory()->create();
    $role = siteScopedAuthoringRole('editor');
    $user->assignRoleForSite($pageUrl->site, $role);
    actingAs($user);

    $regions = siteScopedAuthoringBeaconRegions('https://' . $requestDomain . '/current');
    expect($regions)->toHaveCount(4);

    $previousTeam = resolve(PermissionRegistrar::class)->getPermissionsTeamId();
    foreach ($regions as $region) {
        $editUrl = siteScopedAuthoringEditUrl($region);
        expect(parse_url($editUrl, PHP_URL_HOST))->toBe($requestDomain);
        $payload = siteScopedAuthoringPayload($region);
        if ($payload->surface === EditableRegionSurface::LayoutBuilder) {
            // The layout editor also requires the real page-content ability.
            get($editUrl)->assertForbidden();
            expect(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($previousTeam);
            $role->givePermissionTo(Permission::findOrCreate('EditContent:Page', 'web'));
            $user->unsetRelation('roles')->unsetRelation('permissions');
            expect(PermissionTeamContext::run(
                $pageUrl->site_id,
                fn (): bool => Gate::forUser($user)->allows('editContent', $pageUrl->pageable),
                $user,
            ))->toBeTrue();
        }

        get($editUrl)->assertOk();
        expect(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBe($previousTeam);

        expect($payload->currentUrl)->toBe($pageUrl->full_url)
            ->and(ValidateEditableRegionPayloadAction::run($payload, $user)->currentUrl)->toBe($payload->currentUrl);
    }
})->with([
    'domain B beacon with domain A page URL' => ['domain-a-authoring.test', 'domain-b-authoring.test'],
    'domain A beacon with domain B page URL' => ['domain-b-authoring.test', 'domain-a-authoring.test'],
]);

it('returns no authoring markup to anonymous or non-admin visitors on either site domain', function (string $canonicalDomain, string $requestDomain, bool $authenticated): void {
    $pageUrl = siteScopedAuthoringPage($canonicalDomain);
    SiteDomain::factory()->for($pageUrl->site)->for($pageUrl->language)->create([
        'scheme' => 'https', 'domain' => $requestDomain, 'path' => null, 'status' => true, 'default' => false,
    ]);

    if ($authenticated) {
        actingAs(User::factory()->create());
    }

    foreach ([$canonicalDomain, $requestDomain] as $domain) {
        postJson('https://' . $domain . '/beacon', ['url' => 'https://' . $domain . '/current'])
            ->assertOk()
            ->assertExactJson([]);
    }
})->with([
    'anonymous with domain A page URL' => ['domain-a-authoring.test', 'domain-b-authoring.test', false],
    'anonymous with domain B page URL' => ['domain-b-authoring.test', 'domain-a-authoring.test', false],
    'non-admin with domain A page URL' => ['domain-a-authoring.test', 'domain-b-authoring.test', true],
    'non-admin with domain B page URL' => ['domain-b-authoring.test', 'domain-a-authoring.test', true],
]);

it('validates beacon region identities across domains and a fresh full_url lookup', function (bool $otherHost): void {
    $pageUrl = siteScopedAuthoringPage('primary-authoring.test');
    $secondDomain = SiteDomain::factory()->for($pageUrl->site)->for($pageUrl->language)->create([
        'scheme' => 'https', 'domain' => 'secondary-authoring.test', 'path' => null, 'status' => true, 'default' => false,
    ]);
    $user = User::factory()->create();
    $user->assignRole(siteScopedAuthoringRole('super_admin'));
    actingAs($user);
    $regions = siteScopedAuthoringBeaconRegions('https://primary-authoring.test/current');
    expect($regions)->toHaveCount(4);
    $region = array_values($regions)[0];
    $signer = resolve(EditableRegionSigner::class);
    $payload = siteScopedAuthoringPayload($region);

    if ($otherHost) {
        URL::forceRootUrl($secondDomain->full_url);
    }

    get($otherHost ? $signer->signedEditUrl($payload) : siteScopedAuthoringEditUrl($region))->assertOk();
    $resolved = ValidateEditableRegionPayloadAction::run($payload, $user);
    $pageUrl->setRelation('siteDomain', $secondDomain);
    $candidate = resolve(EditableRegionRegistry::class)->regionsFor($pageUrl)[0];

    expect($resolved->currentUrl)->toBe('https://primary-authoring.test/current')
        ->and($signer->idFor($candidate))->toBe(array_key_first($regions))
        ->and(siteScopedAuthoringBeaconRegions('https://secondary-authoring.test/current'))->toHaveKeys(array_keys($regions));
})->with(['fresh full_url' => [false], 'second domain request' => [true]]);

it('rejects payload tampering and a valid region minted for an inaccessible page or site', function (): void {
    $own = siteScopedAuthoringPage('safe-authoring.test');
    $anotherPage = siteScopedAuthoringPage('safe-authoring.test', $own->site, '/other');
    $other = siteScopedAuthoringPage('forbidden-authoring.test');
    SiteDomain::factory()->for($other->site)->for($other->language)->create([
        'scheme' => 'https', 'domain' => 'forbidden-alias.test', 'path' => null, 'status' => true, 'default' => false,
    ]);
    $user = User::factory()->create();
    $user->assignRoleForSite($own->site, siteScopedAuthoringRole('editor'));
    $user->assignRoleForSite($other->site, siteScopedAuthoringRole('administrator', false));
    actingAs($user);
    $signer = resolve(EditableRegionSigner::class);
    $payload = resolve(EditableRegionRegistry::class)->regionsFor($own)[0];
    $global = User::factory()->create();
    $global->assignRole(siteScopedAuthoringRole('super_admin'));
    actingAs($global);
    $foreignRegions = siteScopedAuthoringBeaconRegions('https://forbidden-alias.test/current');
    expect($foreignRegions)->toHaveCount(4);
    actingAs($user);

    get($signer->signedEditUrl($payload))->assertOk();
    get(siteScopedAuthoringEditUrl(array_values($foreignRegions)[0]))->assertForbidden();

    $anotherPageId = $anotherPage->getKey();
    throw_unless(is_int($anotherPageId), RuntimeException::class, 'Expected an integer page URL key.');
    $changedPage = clone $payload;
    $changedPage->pageUrlId = $anotherPageId;

    $changedSite = clone $payload;
    $changedSite->siteId = $other->site_id;

    $changedUrl = clone $payload;
    $changedUrl->currentUrl = 'https://forbidden-authoring.test/current';

    foreach (['pageUrlId' => $changedPage, 'siteId' => $changedSite, 'currentUrl' => $changedUrl] as $key => $changed) {
        $value = $changed->toArray()[$key];
        get($signer->signedEditUrl($changed))->assertForbidden();

        $envelope = capell_json_array((string) base64_decode(strtr($signer->encode($payload), '-_', '+/'), true));
        $data = $envelope['data'];
        throw_unless(is_array($data), RuntimeException::class, 'Expected signed region data.');
        $data[$key] = $value;
        $envelope['data'] = $data;
        $tampered = rtrim(strtr(base64_encode(json_encode($envelope, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $url = URL::temporarySignedRoute('capell-frontend.authoring.edit', now()->addMinutes(15), ['payload' => $tampered]);
        get($url)->assertForbidden();
    }

    get(URL::temporarySignedRoute('capell-frontend.authoring.edit', now()->subMinute(), ['payload' => $signer->encode($payload)]))->assertForbidden();
    get(str_replace('signature=', 'signature=invalid', $signer->signedEditUrl($payload)))->assertForbidden();

    expect(resolve(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();
});
