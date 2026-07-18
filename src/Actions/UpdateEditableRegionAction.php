<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionField;
use Capell\FrontendAuthoring\Enums\EditableRegionSaveStatus;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static array{cleared: int, urls: list<string>, status: string, redirect_url: string|null} run(EditableRegionPayloadData $payload, string $value, AuthenticatableContract $user)
 */
class UpdateEditableRegionAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array{cleared: int, urls: list<string>, status: string, redirect_url: string|null}
     */
    public function handle(EditableRegionPayloadData $payload, string $value, AuthenticatableContract $user): array
    {
        $payload = ValidateEditableRegionPayloadAction::run($payload, $user);

        /** @var class-string<Model> $modelClass */
        $modelClass = $payload->model;
        abort_unless(is_subclass_of($modelClass, Model::class), 403);

        $record = $modelClass::query()->findOrFail($payload->recordKey);
        throw_unless($record instanceof Model, RuntimeException::class, 'Editable region record must resolve to an Eloquent model.');

        $urls = CollectAffectedCachedUrlsAction::run($record);

        if ($this->shouldRequireApproval($record)) {
            return $this->saveForApproval($record, $payload, $value, $user, $urls);
        }

        $this->applyValue($record, $payload, $this->valueForStorage($payload, $value));
        $record->save();

        $cleared = ClearAffectedCachedUrlsAction::run($record, $urls, $payload->currentUrl);

        return [
            'cleared' => $cleared,
            'urls' => $urls,
            'status' => EditableRegionSaveStatus::Published->value,
            'redirect_url' => null,
        ];
    }

    /**
     * @param  list<string>  $urls
     * @return array{cleared: int, urls: list<string>, status: string, redirect_url: string|null}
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
            'cleared' => 0,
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
