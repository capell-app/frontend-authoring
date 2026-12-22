<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Livewire;

use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Actions\UpdateEditableRegionAction;
use Capell\FrontendAuthoring\Actions\ValidateEditableRegionPayloadAction;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Capell\FrontendAuthoring\Exceptions\EditableRegionConflictException;
use Capell\FrontendAuthoring\Exceptions\EditableRegionNeedsPageEditorException;
use Capell\FrontendAuthoring\Exceptions\UnsupportedEditableRegionValueException;
use Capell\FrontendAuthoring\Support\EditableRegionFieldVersion;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component as LivewireComponent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @property Schema $form
 */
class EditRegionField extends LivewireComponent implements HasForms
{
    use InteractsWithForms;

    #[Locked]
    public string $payload;

    #[Locked]
    public string $label = '';

    #[Locked]
    public string $type = 'text';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?string $savedStatus = null;

    /**
     * Why the last save was refused (validation, conflict or needs_page_editor), so the editor can say
     * the edit was not saved. The value stays in the field; this only drives the notice.
     */
    #[Locked]
    public ?string $saveFailure = null;

    public function mount(string $payload): void
    {
        $this->payload = $payload;
        $this->withSitePermissionScope(fn () => $this->mountRegion());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                $this->field(),
            ]);
    }

    public function save(): void
    {
        $this->withSitePermissionScope(fn () => $this->saveRegion());
    }

    public function render(): View
    {
        return view('capell::editor.livewire.edit-region-field');
    }

    private function mountRegion(): void
    {
        $user = $this->authorizeAdmin();
        $region = $this->region($user);
        $record = $this->record($region);
        $region = $region->withFieldVersion((new EditableRegionFieldVersion)->forField($record, $region->field));
        $this->payload = resolve(EditableRegionSigner::class)->encode($region);
        $this->label = $region->label;
        $this->type = $region->type->value;

        $this->form->fill([
            'value' => $this->currentValue($region, $record),
        ]);
    }

    private function saveRegion(): void
    {
        $user = $this->authorizeAdmin();
        $this->saveFailure = null;

        try {
            /** @var array{value?: mixed} $state */
            $state = $this->form->getState();
            $value = $state['value'] ?? '';

            if (! is_string($value)) {
                throw ValidationException::withMessages([
                    'data.value' => __('validation.string', ['attribute' => $this->label]),
                ]);
            }
        } catch (ValidationException $validationException) {
            $this->saveFailure = 'validation';
            $this->savedStatus = null;

            throw $validationException;
        }

        $region = $this->region($user);

        try {
            $result = resolve(UpdateEditableRegionAction::class)->handle($region, $value, $user);
        } catch (EditableRegionConflictException $editableRegionConflictException) {
            $this->refuse('conflict', $editableRegionConflictException->getMessage());

            return;
        } catch (HttpExceptionInterface $httpException) {
            // A 409 that reaches here is the action saying the edit needs review but no approval
            // workflow can take it; the person is sent to the page editor, as for a refused review.
            if (! $httpException instanceof EditableRegionNeedsPageEditorException && $httpException->getStatusCode() !== 409) {
                throw $httpException;
            }

            $this->refuse('needs_page_editor', __('capell-frontend-authoring::authoring.needs_page_editor'));

            return;
        }

        $this->resetErrorBag('data.value');
        $this->payload = resolve(EditableRegionSigner::class)->encode(
            $region->withFieldVersion($result['field_version']),
        );
        $this->savedStatus = $result['status'];

        $this->dispatch(
            'capell-authoring-saved',
            cleared: $result['cleared'],
            urls: $result['urls'],
            status: $result['status'],
            redirectUrl: $result['redirect_url'],
        );
    }

    private function refuse(string $failure, string $message): void
    {
        $this->addError('data.value', $message);
        $this->saveFailure = $failure;
        $this->savedStatus = null;
    }

    private function field(): Component
    {
        $type = EditableRegionInputType::from($this->type);

        if ($type === EditableRegionInputType::Text) {
            return TextInput::make('value')
                ->label($this->label)
                ->required($this->fieldIsRequired())
                ->maxLength(65535);
        }

        return Textarea::make('value')
            ->label($this->label)
            ->required($this->fieldIsRequired())
            ->rows($type->textareaRows())
            ->maxLength(65535);
    }

    /**
     * Only metadata fields such as the meta description are optional; the title, page content and
     * any contributed region's own attributes stay required.
     */
    private function fieldIsRequired(): bool
    {
        return ! str_starts_with(resolve(EditableRegionSigner::class)->decode($this->payload)->field, 'meta.');
    }

    private function currentValue(EditableRegionPayloadData $region, Model $record): string
    {
        if ($region->fieldKind()->isDirectAttribute()) {
            $value = $record->getAttribute($region->field);
        } elseif ($region->fieldKind()->isMetaAttribute()) {
            $value = data_get((array) $record->getAttribute('meta'), substr($region->field, 5));
        } else {
            abort(403);
        }

        // Serialising structured content into a text control would change its storage shape on save.
        if (! is_string($value) && $value !== null) {
            throw new UnsupportedEditableRegionValueException;
        }

        return $value ?? '';
    }

    private function record(EditableRegionPayloadData $region): Model
    {
        $modelClass = $region->model;

        abort_unless(is_subclass_of($modelClass, Model::class), 403);

        $record = $modelClass::query()->findOrFail($region->recordKey);
        abort_unless($record instanceof Model, 403);

        return $record;
    }

    private function region(AuthenticatableContract $user): EditableRegionPayloadData
    {
        return resolve(ValidateEditableRegionPayloadAction::class)->handle(
            resolve(EditableRegionSigner::class)->decode($this->payload),
            $user,
        );
    }

    private function authorizeAdmin(): AuthenticatableContract
    {
        $user = auth()->user();

        abort_unless($user instanceof AuthenticatableContract, 403);
        abort_unless(resolve(AdminAccessCheckerInterface::class)->isAdmin($user), 403);

        return $user;
    }

    /** @param Closure(): void $operation */
    private function withSitePermissionScope(Closure $operation): void
    {
        if (! config('permission.teams')) {
            $operation();

            return;
        }

        $user = auth()->user();
        abort_unless($user instanceof AuthenticatableContract, 403);
        $payload = resolve(EditableRegionSigner::class)->decode($this->payload);

        PermissionTeamContext::run(
            SiteAccess::forActor($user)->isGlobal() ? null : $payload->siteId,
            function () use ($operation): null {
                $operation();

                return null;
            },
            $user instanceof Model ? $user : null,
        );
    }
}
