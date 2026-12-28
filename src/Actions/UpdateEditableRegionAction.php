<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Frontend\Actions\RenderHtmlContentAction;
use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionField;
use Capell\FrontendAuthoring\Enums\EditableRegionSaveStatus;
use Capell\FrontendAuthoring\Exceptions\EditableRegionConflictException;
use Capell\FrontendAuthoring\Exceptions\EditableRegionNeedsPageEditorException;
use Capell\FrontendAuthoring\Support\EditableRegionFieldVersion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static array{cleared: int, urls: list<string>, status: string, redirect_url: string|null, field_version: string} run(EditableRegionPayloadData $payload, string $value, AuthenticatableContract $user)
 */
class UpdateEditableRegionAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array{cleared: int, urls: list<string>, status: string, redirect_url: string|null, field_version: string}
     */
    public function handle(EditableRegionPayloadData $payload, string $value, AuthenticatableContract $user): array
    {
        $payload = ValidateEditableRegionPayloadAction::run($payload, $user);

        /** @var class-string<Model> $modelClass */
        $modelClass = $payload->model;
        abort_unless(is_subclass_of($modelClass, Model::class), 403);

        /** @var array{record: Model, urls: list<string>, status: string, redirect_url: string|null} $outcome */
        $outcome = DB::transaction(function () use ($modelClass, $payload, $user, $value): array {
            $record = $modelClass::query()
                ->whereKey($payload->recordKey)
                ->lockForUpdate()
                ->firstOrFail();
            throw_unless($record instanceof Model, RuntimeException::class, 'Editable region record must resolve to an Eloquent model.');

            $fieldVersion = new EditableRegionFieldVersion;

            if (! hash_equals($payload->fieldVersion, $fieldVersion->forField($record, $payload->field))) {
                throw new EditableRegionConflictException;
            }

            $urls = CollectAffectedCachedUrlsAction::run($record);

            if ($this->shouldRequireApproval($record, $user)) {
                $approvalOutcome = $this->saveForApproval($record, $payload, $value, $user, $urls);

                return [
                    'record' => $record,
                    ...$approvalOutcome,
                ];
            }

            $this->applyValue($record, $payload, $this->valueForStorage($payload, $value));
            $record->save();
            $this->recordPageRevision($record);
            $fieldVersion->advance($record, $payload->field);

            return [
                'record' => $record,
                'urls' => $urls,
                'status' => EditableRegionSaveStatus::Published->value,
                'redirect_url' => null,
            ];
        });

        $record = $outcome['record']->fresh();
        throw_unless($record instanceof Model, RuntimeException::class, 'Editable region record must remain available after saving.');

        $cleared = $outcome['status'] === EditableRegionSaveStatus::Published->value
            ? ClearAffectedCachedUrlsAction::run($record, $outcome['urls'], $payload->currentUrl)
            : 0;

        return [
            'cleared' => $cleared,
            'urls' => $outcome['urls'],
            'status' => $outcome['status'],
            'redirect_url' => $outcome['redirect_url'],
            'field_version' => (new EditableRegionFieldVersion)->forField($record, $payload->field),
        ];
    }

    /**
     * @param  list<string>  $urls
     * @return array{urls: list<string>, status: string, redirect_url: string|null}
     */
    private function saveForApproval(
        Model $record,
        EditableRegionPayloadData $payload,
        string $value,
        AuthenticatableContract $actor,
        array $urls,
    ): array {
        abort_unless(app()->bound(EditableRegionApprovalWorkflow::class), 409);

        $workflow = resolve(EditableRegionApprovalWorkflow::class);

        throw_unless($workflow instanceof EditableRegionApprovalWorkflow, RuntimeException::class, 'Editable region approval workflow binding is invalid.');
        abort_unless($workflow->supports($record), 409);

        try {
            $previewUrl = $workflow->saveForApproval(
                $record,
                $actor,
                $payload->currentUrl,
                function (Model $editableRecord) use ($payload, $value): void {
                    $this->applyValue(
                        $editableRecord,
                        $payload,
                        $this->valueForStorage($payload, $value),
                    );
                },
            );
        } catch (AuthorizationException) {
            // The workflow will not take this person's edit (it would leave a
            // draft they cannot open). Nothing is saved: the whole edit runs in
            // one transaction. Send them to the page editor, which can stage it.
            throw new EditableRegionNeedsPageEditorException;
        } catch (LogicException $logicException) {
            // The live revision no longer moves when a draft is created, so a second editor holding
            // the old token reaches the workflow's "already drafted by another workspace" guard.
            // Report it as the same edit conflict they would have seen before.
            if (str_contains($logicException->getMessage(), 'already shadowed by workspace')) {
                throw new EditableRegionConflictException;
            }

            throw $logicException;
        }

        return [
            'urls' => $urls,
            'status' => EditableRegionSaveStatus::PendingApproval->value,
            'redirect_url' => $previewUrl,
        ];
    }

    /**
     * A translation saved directly bypasses the admin save path, so announce the
     * owning page's save through Core's page-saved route. That is what records
     * the revision (actor, edit source) and refreshes the listeners keyed on it.
     */
    private function recordPageRevision(Model $record): void
    {
        if (! $record instanceof Translation) {
            return;
        }

        $page = $record->translatable;

        if ($page instanceof Pageable) {
            PageSavedAction::run($page, ['_inline_edit' => true]);
        }
    }

    private function shouldRequireApproval(Model $record, AuthenticatableContract $user): bool
    {
        // Someone whose changes to a page visitors see go to review never writes
        // its live fields, whatever the package setting: the edit goes through
        // the approval workflow, and without one it is refused.
        if ($this->changesNeedReview($record, $user)) {
            return true;
        }

        if (config('capell-frontend-authoring.workflow.require_approval') !== true) {
            return false;
        }

        return array_key_exists('workspace_id', $record->getAttributes())
            || in_array('workspace_id', $record->getFillable(), true);
    }

    private function changesNeedReview(Model $record, AuthenticatableContract $user): bool
    {
        $page = $record instanceof Translation ? $record->translatable : $record;

        return $page instanceof Model && PageReviewGuard::requiresReview($user, $page);
    }

    private function applyValue(Model $record, EditableRegionPayloadData $payload, string $value): void
    {
        $field = $payload->fieldKind();

        if ($field->isDirectAttribute()) {
            $record->setAttribute($payload->field, $value);

            return;
        }

        if ($field->isMetaAttribute()) {
            $meta = (array) $record->getAttribute('meta');
            // A whitespace-only metadata value is an empty one: store null so the page falls back
            // to its default instead of emitting a blank tag.
            Arr::set($meta, substr($payload->field, 5), trim($value) === '' ? null : $value);
            $record->setAttribute('meta', $meta);

            return;
        }

        abort(403);
    }

    private function valueForStorage(EditableRegionPayloadData $payload, string $value): string
    {
        if ($payload->fieldKind() !== EditableRegionField::Content) {
            return $value;
        }

        // Anyone with the edit permission can reach this surface, not only a super-admin, so the
        // markup is sanitised before it is stored. Use the policy the public renderer applies, so
        // what is saved is what would render and legitimate content (classes, relative links and
        // images, figures) survives. {{ token }} placeholders are shielded so the sanitiser does
        // not percent-encode them before render-time interpolation. The placeholder is
        // root-relative so one at the start of a link (href="{{ site.url }}/x") stays a URL
        // the sanitiser keeps; the slash belongs to the placeholder and is restored away.
        $tokens = [];
        $shielded = preg_replace_callback(
            '/\{\{\s*[A-Za-z]\w*(?:\.[A-Za-z]\w*)*\s*\}\}/',
            function (array $match) use (&$tokens): string {
                $placeholder = '/capelltoken' . count($tokens) . 'end';
                $tokens[$placeholder] = $match[0];

                return $placeholder;
            },
            $value,
        ) ?? $value;

        return strtr((string) RenderHtmlContentAction::run($shielded), $tokens);
    }
}
