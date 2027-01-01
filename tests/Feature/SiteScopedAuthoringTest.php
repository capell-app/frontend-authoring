<?php

declare(strict_types=1);

use Capell\Admin\Providers\AdminServiceProvider as CapellAdminServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Tests\Fixtures\Models\User;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    CapellCore::forcePackageInstalled(CapellAdminServiceProvider::$packageName);
    // The application has booted by now. Register the admin package the way the installer does, which is the one
    // late registration its provider allows (never under Octane or while a Livewire update may be served).
    resolve(PackageSurfaceRegistrar::class)->duringPackageInstallation(
        fn (): ServiceProvider => app()->register(CapellAdminServiceProvider::class),
    );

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

    // This package's test app has no admin panel, so give it one, and the page editor the route name an installed admin uses.
    resolve(PanelRegistry::class)->register(Panel::make()->id('admin')->path('admin')->default());
    Route::get('/admin/pages/{record}/edit', fn (): string => '')->name('filament.admin.resources.pages.edit');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function siteScopedAuthoringPage(string $domain): PageUrl
{
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
    SiteDomain::factory()->for($site)->for($language)->create([
        'scheme' => 'https', 'domain' => $domain, 'path' => null, 'status' => true, 'default' => true,
    ]);

    return PageUrl::factory()->for($site)->for($language)->page(Page::factory()->site($site)->create())->create(['url' => '/current']);
}

function siteScopedAuthoringRole(string $name, bool $canEdit = true): Role
{
    $role = Role::findOrCreate($name, 'web');
    throw_unless($role instanceof Role, RuntimeException::class, 'Expected an authoring role model.');

    if ($canEdit) {
        $role->givePermissionTo(Permission::findOrCreate('Update:Page', 'web'));
    }

    return $role;
}

/** The answer the button gets on that domain's page, and nothing about the domain comes from the body alone. */
function siteScopedAuthoringEditLink(string $domain): ?string
{
    $link = postJson('https://' . $domain . '/beacon', ['url' => 'https://' . $domain . '/current'])
        ->assertOk()
        ->assertJsonPath('staff', true)
        ->json('edit.url');

    return is_string($link) ? $link : null;
}

it('offers the button only on the site where the person may edit, whatever site is active', function (): void {
    $own = siteScopedAuthoringPage('own-authoring.test');
    $other = siteScopedAuthoringPage('other-authoring.test');
    $user = User::factory()->create();
    $user->assignRoleForSite($own->site, siteScopedAuthoringRole('editor'));
    $user->assignRoleForSite($other->site, siteScopedAuthoringRole('administrator', false));
    actingAs($user);
    // The rights of another site are active while the page asks.
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($other->site_id);

    expect(siteScopedAuthoringEditLink('own-authoring.test'))->toContain('/admin/pages/' . $own->pageable_id)
        ->and(siteScopedAuthoringEditLink('other-authoring.test'))->toBeNull();
});

it('offers the button on every site to a person with rights everywhere', function (): void {
    siteScopedAuthoringPage('global-first.test');
    siteScopedAuthoringPage('global-second.test');
    $user = User::factory()->create();
    $user->assignRole(siteScopedAuthoringRole('super_admin'));
    actingAs($user);

    expect(siteScopedAuthoringEditLink('global-first.test'))->not->toBeNull()
        ->and(siteScopedAuthoringEditLink('global-second.test'))->not->toBeNull();
});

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
