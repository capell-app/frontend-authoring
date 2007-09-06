<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionField;
use Capell\FrontendAuthoring\Enums\EditableRegionSaveStatus;
use Capell\FrontendAuthoring\Exceptions\EditableRegionConflictException;
use Capell\FrontendAuthoring\Support\EditableRegionFieldVersion;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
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

            if ($this->shouldRequireApproval($record)) {
                $approvalOutcome = $this->saveForApproval($record, $payload, $value, $user, $urls);
                $fieldVersion->advance($record, $payload->field);

                return [
                    'record' => $record,
                    ...$approvalOutcome,
                ];
            }

            $this->applyValue($record, $payload, $this->valueForStorage($payload, $value));
            $record->save();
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

        return [
            'urls' => $urls,
            'status' => EditableRegionSaveStatus::PendingApproval->value,
            'redirect_url' => $previewUrl,
        ];
    }

    private function shouldRequireApproval(Model $record): bool
    {
        if (config('capell-frontend-authoring.workflow.require_approval') !== true) {
            return false;
        }

        return array_key_exists('workspace_id', $record->getAttributes())
            || in_array('workspace_id', $record->getFillable(), true);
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
            Arr::set($meta, substr($payload->field, 5), $value);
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

        // Frontend Authoring is an admin-only signed editor surface. Keep content
        // HTML exactly as submitted; public output policy stays with Capell's
        // normal rendering/theme layer.
        return $value;
    }
}
