<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Actions\UpdateEditableRegionAction;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Exceptions\EditableRegionNeedsPageEditorException;
use Capell\FrontendAuthoring\Health\FrontendAuthoringHealthCheck;
use Capell\FrontendAuthoring\Http\Middleware\PassThroughActivityMiddleware;
use Capell\FrontendAuthoring\Http\Requests\BeaconRequest;
use Capell\FrontendAuthoring\Livewire\EditRegionField;
use Capell\FrontendAuthoring\Support\EditableRegionRegistry;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Capell\FrontendAuthoring\Tests\Fixtures\EverybodyMayPublishPolicy;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Gate::policy(Page::class, EverybodyMayPublishPolicy::class);
    Livewire::component('edit-region-field', EditRegionField::class);
});

it('declares beacon validation and passes activity middleware through unchanged', function (): void {
    $request = new BeaconRequest;
    $middleware = new PassThroughActivityMiddleware;
    $httpRequest = Request::create('/beacon', Symfony\Component\HttpFoundation\Request::METHOD_POST, ['url' => 'https://example.test/page']);

    $response = $middleware->handle(
        $httpRequest,
        fn (Request $nextRequest): string => 'handled:' . $nextRequest->string('url')->toString(),
    );

    expect($request->authorize())->toBeTrue()
        ->and($request->rules())->toBe([
            'url' => ['required', 'url', 'max:2048'],
        ])
        ->and($response)->toBe('handled:https://example.test/page')
        ->and(FrontendAuthoringHealthCheck::compatibleCapellApiVersion())->toBe('^1.0');
});

it('loads current editable values and saves text updates from the livewire editor', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation([
        'title' => 'Original title',
        'content' => '<p>Original content</p>',
        'meta' => ['seo' => ['description' => 'Original description']],
    ]);
    $payload = editableRegionFieldPayload($translation, 'title');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertSet('label', 'Page title')
        ->assertSet('type', 'text')
        ->assertSet('data.value', 'Original title')
        ->set('data.value', 'Updated title')
        ->call('save')
        ->assertSet('savedStatus', 'published')
        ->assertDispatched('capell-authoring-saved');

    expect($translation->fresh()?->title)->toBe('Updated title');
});

it('does not offer structured content for inline editing and rejects a forged content region', function (): void {
    config(['app.debug' => false]);
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation();
    $page = $translation->translatable;
    assert($page instanceof Page);
    $textRegion = resolve(EditableRegionSigner::class)->decode(editableRegionFieldPayload($translation, 'content', type: 'html'));

    $page->forceFill(['content_structure_override' => 'blocks'])->save();
    $content = [['type' => 'content', 'data' => ['content' => '<p>Home page content</p>']]];
    $translation->forceFill(['content' => $content])->save();

    $page->setRelation('translation', $translation->fresh());
    $pageUrl = PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->firstOrFail();
    $pageUrl->setRelation('pageable', $page);

    $fields = array_map(
        fn (EditableRegionPayloadData $region): string => $region->field,
        resolve(EditableRegionRegistry::class)->regionsFor($pageUrl),
    );
    expect($fields)->not->toContain('content');

    get(resolve(EditableRegionSigner::class)->signedEditUrl($textRegion))->assertForbidden();

    expect($translation->fresh()?->content)->toBe($content);
});

it('lets an editor clear the optional meta description but not the title', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['meta' => ['description' => 'Original description']]);

    Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'meta.description', type: 'textarea')])
        ->set('data.value', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('savedStatus', 'published');

    expect(data_get($translation->fresh()?->meta, 'description'))->toBeIn(['', null]);

    Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'title')])
        ->set('data.value', '')
        ->call('save')
        ->assertHasErrors(['data.value' => 'required']);
});

it('refuses non-string metadata in the signed textarea editor without changing it', function (mixed $value): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['meta' => ['description' => $value]]);
    $signer = resolve(EditableRegionSigner::class);
    $region = $signer->decode(editableRegionFieldPayload($translation, 'meta.description', type: 'textarea'));

    getJson($signer->signedEditUrl($region))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This value cannot be edited as text. Use the page editor to edit structured content.');

    expect($translation->fresh()?->meta)->toHaveKey('description', $value);
})->with([
    'array' => [['nested' => 'Structured description']],
    'number' => [42],
    'boolean' => [false],
]);

it('keeps string and absent values usable in the region editor', function (?string $value): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['meta' => ['description' => $value]]);
    $payload = editableRegionFieldPayload($translation, 'meta.description', type: 'textarea');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertSet('data.value', $value ?? '')
        ->set('data.value', 'Updated description')
        ->call('save')
        ->assertHasNoErrors();

    expect($translation->fresh()?->meta)->toHaveKey('description', 'Updated description');
})->with(['string' => ['Original description'], 'empty' => [''], 'null' => [null]]);

it('rejects array form state without saving it', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation();
    $payload = editableRegionFieldPayload($translation, 'content', type: 'html');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->set('data.value', ['unexpected' => 'Array input'])
        ->call('save')
        ->assertHasErrors('data.value')
        ->assertNotDispatched('capell-authoring-saved');

    expect($translation->fresh()?->content)->toBe('<p>Original content</p>');
});

it('refreshes the field version after a successful save', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);
    $payload = editableRegionFieldPayload($translation, 'title');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->set('data.value', 'First update')
        ->call('save')
        ->assertHasNoErrors()
        ->set('data.value', 'Second update')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('savedStatus', 'published');

    expect($translation->fresh()?->title)->toBe('Second update');
});

it('shows a translated conflict without discarding the unsaved value', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);
    $payload = editableRegionFieldPayload($translation, 'title');
    $component = Livewire::test('edit-region-field', ['payload' => $payload]);

    $translation->forceFill(['title' => 'Another editor saved this'])->save();

    $component
        ->set('data.value', 'My unsaved edit')
        ->call('save')
        ->assertHasErrors('data.value')
        ->assertSee(__('capell-frontend-authoring::authoring.edit_conflict'))
        ->assertSet('data.value', 'My unsaved edit')
        ->assertSet('savedStatus', null)
        ->assertNotDispatched('capell-authoring-saved');

    expect($translation->fresh()?->title)->toBe('Another editor saved this');
});

it('tells the editor a refused save did not save, and keeps the edit', function (string $failure, string $banner, string $reason, Closure $provoke): void {
    // Bug caught: a refused save left the editor with only a faint field error, so it looked as if nothing had happened.
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);
    $component = Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'title')]);

    $provoke($translation, $component);

    $component
        ->assertHasErrors('data.value')
        ->assertSet('saveFailure', $failure)
        ->assertSeeHtml('data-capell-authoring-save-failed="' . $failure . '"')
        ->assertSee(__($banner))
        ->assertSee(__($reason, ['attribute' => 'page title']))
        ->assertNotDispatched('capell-authoring-saved');
})->with([
    'validation error' => ['validation', 'capell-frontend-authoring::authoring.save_failures.validation', 'validation.required', function (Translation $translation, Testable $component): void {
        $component->set('data.value', '')->call('save');
    }],
    'save conflict' => ['conflict', 'capell-frontend-authoring::authoring.save_failures.not_saved', 'capell-frontend-authoring::authoring.edit_conflict', function (Translation $translation, Testable $component): void {
        $translation->forceFill(['title' => 'Another editor saved this'])->save();
        $component->set('data.value', 'My unsaved edit')->call('save');
    }],
    'no approval workflow (409 from the action)' => ['needs_page_editor', 'capell-frontend-authoring::authoring.save_failures.not_saved', 'capell-frontend-authoring::authoring.needs_page_editor', function (Translation $translation, Testable $component): void {
        UpdateEditableRegionAction::mock()->shouldReceive('handle')->once()->andThrow(new HttpException(409));
        $component->set('data.value', 'My unsaved edit')->call('save');
    }],
    'review needs the page editor' => ['needs_page_editor', 'capell-frontend-authoring::authoring.save_failures.not_saved', 'capell-frontend-authoring::authoring.needs_page_editor', function (Translation $translation, Testable $component): void {
        UpdateEditableRegionAction::mock()->shouldReceive('handle')->once()->andThrow(new EditableRegionNeedsPageEditorException);
        $component->set('data.value', 'My unsaved edit')->call('save');
    }],
]);

it('keeps the unsaved value when a save needs the page editor, and does not hide other HTTP errors', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);
    $component = Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'title')]);

    UpdateEditableRegionAction::mock()->shouldReceive('handle')->once()->andThrow(new HttpException(409));
    $component->set('data.value', 'My unsaved edit')->call('save')->assertSet('data.value', 'My unsaved edit');

    UpdateEditableRegionAction::mock()->shouldReceive('handle')->once()->andThrow(new HttpException(403));
    $component->call('save')->assertForbidden();
});

it('keeps the unsaved value and says who won when a save conflicts', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);
    $component = Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'title')]);
    $translation->forceFill(['title' => 'Another editor saved this'])->save();

    $component
        ->set('data.value', 'My unsaved edit')
        ->call('save')
        ->assertSet('data.value', 'My unsaved edit')
        ->assertSee('Someone else saved this content first.')
        ->assertSee('Your edit stays here until you close the editor.')
        ->assertDontSee('Your edit is still here');

    expect($translation->fresh()?->title)->toBe('Another editor saved this');
});

it('clears the failure notice once a later save works', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $translation = createEditRegionFieldTranslation(['title' => 'Original title']);

    Livewire::test('edit-region-field', ['payload' => editableRegionFieldPayload($translation, 'title')])
        ->set('data.value', '')
        ->call('save')
        ->assertSet('saveFailure', 'validation')
        ->set('data.value', 'Fixed title')
        ->call('save')
        ->assertSet('saveFailure', null)
        ->assertSet('savedStatus', 'published')
        ->assertDontSee(__('capell-frontend-authoring::authoring.save_failures.validation'));
});

it('puts a failed-request notice and its messages in the editor shell so a 419 or 500 is explained', function (): void {
    // Bug caught: an expired session or a server error on Save showed nothing in the shell, or Livewire's own unexplained dialog.
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();
    actingAs(User::factory()->create());

    $signer = resolve(EditableRegionSigner::class);
    $translation = createEditRegionFieldTranslation();
    $payload = $signer->decode(editableRegionFieldPayload($translation, 'title'));

    $response = get($signer->signedEditUrl($payload));
    $response->assertOk();
    $response->assertElementExists('[data-capell-authoring-save-failure][role="alert"][hidden]');

    preg_match('/data-capell-authoring-save-failure[^>]*data-messages="([^"]*)"/', (string) $response->getContent(), $matches);
    $messages = json_decode(html_entity_decode($matches[1] ?? ''), true);

    $expected = ['session_expired', 'server_error', 'unreachable', 'forbidden', 'rejected', 'needs_page_editor'];

    expect($messages)->toBeArray()->toHaveKeys($expected);
    assert(is_array($messages));

    foreach ($expected as $key) {
        expect($messages[$key])->toBe(__($key === 'needs_page_editor' ? 'capell-frontend-authoring::authoring.needs_page_editor' : 'capell-frontend-authoring::authoring.save_failures.' . $key));
    }

    expect($messages['server_error'])->toContain('Something went wrong on the server.');
    expect($messages['session_expired'])->toContain('session expired');
});

it('loads meta values and uses textarea controls for non-text editable regions', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation([
        'meta' => ['description' => 'Original description'],
    ]);
    $payload = editableRegionFieldPayload($translation, 'meta.description', type: 'textarea');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertSet('type', 'textarea')
        ->assertSet('data.value', 'Original description')
        ->set('data.value', 'Updated description')
        ->call('save')
        ->assertSet('savedStatus', 'published');

    expect($translation->fresh()?->meta)->toHaveKey('description', 'Updated description');
});

it('rejects admin users without frontend authoring edit permission', function (): void {
    bindEditRegionFieldAdminAccess(true);

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation();
    $payload = editableRegionFieldPayload($translation, 'title');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertForbidden();
});

it('revalidates signed payloads against the current editable manifest before saving', function (): void {
    bindEditRegionFieldAdminAccess(true);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation();
    $payload = editableRegionFieldPayload($translation, 'title');

    $component = Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertSet('data.value', 'Original title');

    config(['capell-frontend-authoring.selectors.page_title' => '[data-now-different]']);

    $component
        ->set('data.value', 'Should not save')
        ->call('save')
        ->assertForbidden();

    expect($translation->fresh()?->title)->toBe('Original title');
});

it('rejects non-admin users in the livewire editor', function (): void {
    bindEditRegionFieldAdminAccess(false);
    allowEditRegionFieldFrontendAuthoringEdits();

    $user = User::factory()->create();
    actingAs($user);

    $translation = createEditRegionFieldTranslation();
    $payload = editableRegionFieldPayload($translation, 'content', type: 'html');

    Livewire::test('edit-region-field', ['payload' => $payload])
        ->assertForbidden();
});

function bindEditRegionFieldAdminAccess(bool $isAdmin): void
{
    app()->instance(AdminAccessCheckerInterface::class, new readonly class($isAdmin) implements AdminAccessCheckerInterface
    {
        public function __construct(private bool $isAdmin) {}

        #[Override]
        public function isAdmin(Authenticatable $user): bool
        {
            return $this->isAdmin;
        }
    });
}

function allowEditRegionFieldFrontendAuthoringEdits(): void
{
    Gate::before(fn (Authenticatable $user, string $ability): ?bool => $ability === 'frontend-authoring.edit' ? true : null);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createEditRegionFieldTranslation(array $attributes = []): Translation
{
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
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

    $translation = Translation::factory()
        ->translatable($page)
        ->language($language)
        ->create([
            'title' => 'Original title',
            'content' => '<p>Original content</p>',
            'meta' => ['seo' => ['description' => 'Original description']],
            ...$attributes,
        ]);
    PageUrl::factory()
        ->site($site)
        ->language($language)
        ->page($page)
        ->create(['url' => '/current']);

    return $translation;
}

function editableRegionFieldPayload(Translation $translation, string $field, string $type = 'text'): string
{
    $page = $translation->translatable;
    assert($page instanceof Page);

    $pageUrl = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->firstOrFail();

    $page->setRelation('translation', $translation);
    $pageUrl->setRelation('pageable', $page);

    $region = collect(resolve(EditableRegionRegistry::class)->regionsFor($pageUrl))
        ->first(fn (EditableRegionPayloadData $region): bool => $region->field === $field);

    assert($region instanceof EditableRegionPayloadData);
    assert($region->type->value === $type);

    return resolve(EditableRegionSigner::class)->encode($region);
}
