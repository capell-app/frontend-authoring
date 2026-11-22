<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Support\EditableRegionRegistry;
use Illuminate\Support\Facades\Config;

function editableRegionSelectorsFor(string $field): string
{
    $language = Language::factory()->create();
    $site = Site::factory()->create(['language_id' => $language->getKey()]);
    SiteDomain::factory()->for($site)->for($language)->create([
        'scheme' => 'https', 'domain' => 'selectors-' . $site->getKey() . '.test', 'path' => null, 'status' => true, 'default' => true,
    ]);
    $page = Page::factory()->site($site)->create();
    $translation = Translation::factory()->translatable($page)->language($language)->create([
        'title' => 'Title', 'content' => '<p>Body</p>', 'meta' => ['description' => 'Description'],
    ]);
    $page->setRelation('translation', $translation);
    $pageUrl = PageUrl::factory()->for($site)->for($language)->page($page)->create(['url' => '/selectors']);
    $pageUrl->setRelation('pageable', $page);

    $region = collect(resolve(EditableRegionRegistry::class)->regionsFor($pageUrl))
        ->first(static fn (EditableRegionPayloadData $payload): bool => $payload->field === $field);

    return $region instanceof EditableRegionPayloadData ? $region->selector : '';
}

it('attaches the page description control to the title element by default', function (): void {
    expect(editableRegionSelectorsFor('meta.description'))->toBe(editableRegionSelectorsFor('title'));
});

it('moves the page description control with a theme-specific title selector', function (): void {
    Config::set('capell-frontend-authoring.selectors.page_title', '[data-theme-title]');

    expect(editableRegionSelectorsFor('title'))->toBe('[data-theme-title]')
        ->and(editableRegionSelectorsFor('meta.description'))->toBe('[data-theme-title]');
});

it('uses a dedicated description selector when a theme provides one', function (): void {
    Config::set('capell-frontend-authoring.selectors.meta_description', '[data-theme-summary]');

    expect(editableRegionSelectorsFor('meta.description'))->toBe('[data-theme-summary]')
        ->and(editableRegionSelectorsFor('title'))->toBe('#main h1:first-of-type');
});
