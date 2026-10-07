<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class EditableRegionRegistry
{
    public function __construct(
        private readonly EditableRegionFieldVersion $fieldVersion = new EditableRegionFieldVersion,
    ) {}

    /**
     * @return list<EditableRegionPayloadData>
     */
    public function regionsFor(PageUrl $pageUrl): array
    {
        $page = $pageUrl->pageable;

        if (! ($page?->translation instanceof Translation)) {
            return [];
        }

        $translation = $page->translation;
        // Composite eager loading and lazy loading can select different domains.
        // Give built-in and contributed regions the same canonical page identity.
        $pageUrl = clone $pageUrl;
        $pageUrl->setRelation('siteDomain', $pageUrl->siteDomain()->orderByDesc('default')->orderBy('id')->first());
        $currentUrl = $pageUrl->full_url;

        $regions = [
            new EditableRegionPayloadData(
                model: $translation::class,
                recordKey: (int) $translation->getKey(),
                field: 'title',
                label: __('capell-frontend-authoring::authoring.page_title'),
                type: EditableRegionInputType::Text,
                selector: config('capell-frontend-authoring.selectors.page_title', '#main h1:first-of-type'),
                currentUrl: $currentUrl,
                pageUrlId: (int) $pageUrl->getKey(),
                siteId: (int) $pageUrl->site_id,
                languageId: (int) $pageUrl->language_id,
                regionKey: 'page.title',
            ),
            new EditableRegionPayloadData(
                model: $translation::class,
                recordKey: (int) $translation->getKey(),
                field: 'meta.description',
                label: __('capell-frontend-authoring::authoring.meta_description'),
                type: EditableRegionInputType::Textarea,
                selector: config('capell-frontend-authoring.selectors.page_title', '#main h1:first-of-type'),
                currentUrl: $currentUrl,
                pageUrlId: (int) $pageUrl->getKey(),
                siteId: (int) $pageUrl->site_id,
                languageId: (int) $pageUrl->language_id,
                regionKey: 'page.meta.description',
            ),
            new EditableRegionPayloadData(
                model: $translation::class,
                recordKey: (int) $translation->getKey(),
                field: 'content',
                label: __('capell-frontend-authoring::authoring.page_content'),
                type: EditableRegionInputType::Html,
                selector: config('capell-frontend-authoring.selectors.page_content', '#main .content-component:first-of-type'),
                currentUrl: $currentUrl,
                pageUrlId: (int) $pageUrl->getKey(),
                siteId: (int) $pageUrl->site_id,
                languageId: (int) $pageUrl->language_id,
                regionKey: 'page.content',
            ),
        ];

        foreach (app()->tagged('capell-frontend-authoring:editable-regions') as $extender) {
            if (is_callable($extender)) {
                $regions = array_values([...$regions, ...array_filter(
                    (array) $extender($pageUrl),
                    fn (mixed $payload): bool => $payload instanceof EditableRegionPayloadData,
                )]);
            }
        }

        return array_map(
            fn (EditableRegionPayloadData $payload): EditableRegionPayloadData => $this->withCurrentFieldVersion($payload, $translation),
            $regions,
        );
    }

    private function withCurrentFieldVersion(EditableRegionPayloadData $payload, Translation $translation): EditableRegionPayloadData
    {
        $record = $payload->model === $translation::class && $payload->recordKey === $this->translationKey($translation)
            ? $translation
            : $this->record($payload);

        if (! $record instanceof Model) {
            return $payload;
        }

        return $payload->withFieldVersion($this->fieldVersion->forField($record, $payload->field));
    }

    private function record(EditableRegionPayloadData $payload): ?Model
    {
        $modelClass = $payload->model;

        if (! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        return $modelClass::query()->find($payload->recordKey);
    }

    private function translationKey(Translation $translation): int
    {
        $key = $translation->getKey();

        if (is_int($key)) {
            return $key;
        }

        if (is_string($key) && ctype_digit($key)) {
            return (int) $key;
        }

        throw new RuntimeException('Editable region translations must have an integer key.');
    }
}
