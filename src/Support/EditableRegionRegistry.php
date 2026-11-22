<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\ContentStructureResolver;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RuntimeException;

final class EditableRegionRegistry
{
    /** @var array<int, SiteDomain|null> */
    private array $canonicalDomains = [];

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
        // Resolved once per page URL for the lifetime of this registry (one request), not on every call.
        $domainKey = $this->modelKey($pageUrl);
        $this->canonicalDomains[$domainKey] ??= $pageUrl->siteDomain()->orderByDesc('default')->orderBy('id')->first();
        $pageUrl->setRelation('siteDomain', $this->canonicalDomains[$domainKey]);
        $currentUrl = $pageUrl->full_url;

        $regions = [
            new EditableRegionPayloadData(
                model: $translation::class,
                recordKey: (int) $translation->getKey(),
                field: 'title',
                label: __('capell-frontend-authoring::authoring.page_title'),
                type: EditableRegionInputType::Text,
                selector: $this->pageTitleSelector(),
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
                selector: $this->metaDescriptionSelector(),
                currentUrl: $currentUrl,
                pageUrlId: (int) $pageUrl->getKey(),
                siteId: (int) $pageUrl->site_id,
                languageId: (int) $pageUrl->language_id,
                regionKey: 'page.meta.description',
            ),
        ];

        // Block-structured content decodes to an array that a text control cannot round-trip, so the
        // inline editor would only ever answer 422; leave those pages to the page editor.
        if (! ContentStructureResolver::resolve($translation)->isArray()) {
            $regions[] = new EditableRegionPayloadData(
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
            );
        }

        foreach (app()->tagged('capell-frontend-authoring:editable-regions') as $extender) {
            if (is_callable($extender)) {
                $regions = array_values([...$regions, ...array_filter(
                    (array) $extender($pageUrl),
                    fn (mixed $payload): bool => $payload instanceof EditableRegionPayloadData,
                )]);
            }
        }

        $records = $this->contributedRecords($regions, $translation);

        return array_map(
            fn (EditableRegionPayloadData $payload): EditableRegionPayloadData => $this->withCurrentFieldVersion($payload, $translation, $records),
            $regions,
        );
    }

    private function pageTitleSelector(): string
    {
        $selector = config('capell-frontend-authoring.selectors.page_title');

        return is_string($selector) && $selector !== '' ? $selector : '#main h1:first-of-type';
    }

    /**
     * A meta description is not rendered on the page, so unless a theme names an element for it the
     * control follows the page title, including when the title selector is overridden.
     */
    private function metaDescriptionSelector(): string
    {
        $selector = config('capell-frontend-authoring.selectors.meta_description');

        return is_string($selector) && $selector !== '' ? $selector : $this->pageTitleSelector();
    }

    /**
     * Load every contributed region's record with one query per model class rather than one per region.
     *
     * @param  list<EditableRegionPayloadData>  $regions
     * @return array<class-string<Model>, Collection<int, Model>>
     */
    private function contributedRecords(array $regions, Translation $translation): array
    {
        $keysByModel = [];

        foreach ($regions as $payload) {
            if ($payload->model === $translation::class && $payload->recordKey === $this->modelKey($translation)) {
                continue;
            }

            if (is_subclass_of($payload->model, Model::class)) {
                $keysByModel[$payload->model][] = $payload->recordKey;
            }
        }

        $records = [];

        foreach ($keysByModel as $modelClass => $keys) {
            $records[$modelClass] = $modelClass::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy(fn (Model $model): int => $this->modelKey($model));
        }

        return $records;
    }

    /**
     * @param  array<class-string<Model>, Collection<int, Model>>  $records
     */
    private function withCurrentFieldVersion(EditableRegionPayloadData $payload, Translation $translation, array $records): EditableRegionPayloadData
    {
        $record = $payload->model === $translation::class && $payload->recordKey === $this->modelKey($translation)
            ? $translation
            : ($records[$payload->model] ?? null)?->get($payload->recordKey);

        if (! $record instanceof Model) {
            return $payload;
        }

        return $payload->withFieldVersion($this->fieldVersion->forField($record, $payload->field));
    }

    private function modelKey(Model $model): int
    {
        $key = $model->getKey();

        if (is_int($key)) {
            return $key;
        }

        if (is_string($key) && ctype_digit($key)) {
            return (int) $key;
        }

        throw new RuntimeException('Editable region records must have an integer key.');
    }
}
