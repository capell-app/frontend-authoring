<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\Core\Support\TableName;
use Capell\FrontendAuthoring\Enums\EditableRegionField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class EditableRegionFieldVersion
{
    private const string TABLE = 'frontend_authoring_field_revisions';

    public function forField(Model $record, string $field): string
    {
        return $this->hash(
            $this->revisionFor($record, $field),
            $this->fieldValue($record, $field),
        );
    }

    public function advance(Model $record, string $field): void
    {
        $identity = $this->identity($record, $field);
        $updated = $this->revisionQuery($identity)->increment('revision');

        if ($updated > 0) {
            return;
        }

        $inserted = DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
            ...$identity,
            'revision' => 1,
        ]);

        if ($inserted === 0) {
            $this->revisionQuery($identity)->increment('revision');
        }
    }

    private function fieldValue(Model $record, string $field): mixed
    {
        $fieldKind = EditableRegionField::fromValue($field);

        if ($fieldKind->isDirectAttribute()) {
            return $record->getAttributes()[$field] ?? null;
        }

        if ($fieldKind->isMetaAttribute()) {
            $meta = array_key_exists('meta', $record->getAttributes())
                ? (array) $record->getAttribute('meta')
                : [];

            return Arr::get($meta, substr($field, 5));
        }

        throw new RuntimeException(sprintf('Editable region field [%s] cannot be versioned.', $field));
    }

    private function revisionFor(Model $record, string $field): int
    {
        $revision = $this->revisionQuery($this->identity($record, $field))->value('revision');

        return is_int($revision) ? $revision : (is_numeric($revision) ? (int) $revision : 0);
    }

    /**
     * @return array{record_type: class-string<Model>, record_id: int, field: string}
     */
    private function identity(Model $record, string $field): array
    {
        $recordKey = $record->getKey();

        if (is_string($recordKey) && ctype_digit($recordKey)) {
            $recordKey = (int) $recordKey;
        }

        throw_unless(is_int($recordKey), RuntimeException::class, 'Editable region records must have an integer key.');

        return [
            'record_type' => $record::class,
            'record_id' => $recordKey,
            'field' => $field,
        ];
    }

    /** @param array{record_type: class-string<Model>, record_id: int, field: string} $identity */
    private function revisionQuery(array $identity): Builder
    {
        return DB::table(TableName::resolve(self::TABLE))
            ->where('record_type', $identity['record_type'])
            ->where('record_id', $identity['record_id'])
            ->where('field', $identity['field']);
    }

    private function hash(int $revision, mixed $value): string
    {
        return hash('sha256', serialize([
            'revision' => $revision,
            'value' => $value,
        ]));
    }
}
