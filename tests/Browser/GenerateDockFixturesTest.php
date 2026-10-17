<?php

declare(strict_types=1);

/**
 * This test verifies fixture creation rather than browser interactions. It renders the *real* production
 * `capell::authoring.bootstrap-script` view (the exact code path the beacon
 * ships to an authenticated admin) against hand-built banner/region fixtures
 * and writes the result as standalone static HTML documents.
 *
 * `tests/JavaScript/frontend-authoring-dock.test.mjs` (repo root) then drives
 * those fixtures with a real Playwright/Chromium browser to prove the dock's
 * interactive/DOM behaviour: this keeps the authored JS/CSS under real
 * browser assertions instead of PHP string matching, while still exercising
 * the exact markup the beacon serves (no hand duplicated fixture markup).
 *
 * Run this before the Node suite:
 *   ./capell pest packages/frontend-authoring/tests/Browser/GenerateDockFixturesTest.php
 *   node --test tests/JavaScript/frontend-authoring-dock.test.mjs
 */

use Capell\FrontendAuthoring\Data\EditableRegionData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;

function dockFixtureOutputDirectory(): string
{
    $directory = __DIR__ . '/output';

    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    return $directory;
}

/**
 * @param  array<string, array<string, mixed>>  $regions
 * @param  array<string, mixed>  $banner
 */
/**
 * @param  array<string, mixed>  $banner
 * @param  array<string, array<string, mixed>>  $regions
 */
function renderDockFixture(string $name, array $banner, array $regions, string $bodyExtra = ''): void
{
    $script = view('capell::authoring.bootstrap-script', [
        'banner' => $banner,
        'regions' => $regions,
    ])->render();

    $pageTitle = is_string($banner['page'] ?? null) ? $banner['page'] : '';

    $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Frontend authoring dock fixture: {$name}</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: ui-sans-serif, system-ui, sans-serif; min-height: 3200px; }
    #main { padding: 24px; max-width: 900px; }
    .content-component { margin-top: 2400px; padding: 16px; border: 1px dashed #ccc; }
</style>
</head>
<body>
<div id="main">
    <h1>{$pageTitle}</h1>
    <div class="content-component">Body copy for the {$name} fixture.</div>
</div>
{$bodyExtra}
<script>{$script}</script>
</body>
</html>
HTML;

    file_put_contents(dockFixtureOutputDirectory() . '/' . $name . '.html', $html);
}

/**
 * @return array<string, mixed>
 */
function dockFixtureRegion(string $id, string $label, string $selector, ?string $target = null): array
{
    return new EditableRegionData(
        id: $id,
        label: $label,
        type: EditableRegionInputType::Text,
        selector: $selector,
        editUrl: '/authoring/regions/fixture-' . $id,
        target: $target,
    )->toArray();
}

it('writes the frontend authoring dock fixtures used by the Node/Playwright browser suite', function (): void {
    $baseBanner = [
        'page' => 'Example page',
        'url' => '/example-page',
        'updated' => '2 hours ago',
        'updated_by' => 'Jordan Rivers',
        'html_cached' => true,
        'cached_at' => '5 minutes ago',
    ];

    renderDockFixture('zero-regions', $baseBanner, []);

    renderDockFixture('one-region', $baseBanner, [
        'title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title'),
    ]);

    renderDockFixture('contents-regions', $baseBanner, [
        'layout' => dockFixtureRegion('layout', 'Page layout', '#main', 'page-layout'),
        'content' => dockFixtureRegion('content', 'Page content', '#main .content-component', 'page-content'),
        'empty' => dockFixtureRegion('empty', 'Empty page content', '#empty-content', 'empty-page-content'),
    ], '<style>#main, .content-component, #empty-content { display: contents; } h1 { margin: 24px; }</style><div id="empty-content"></div>');

    // Title and description share a selector (as the real EditableRegionRegistry does),
    // so they group into one multi-item control. Content gets its own single control.
    renderDockFixture('many-regions', $baseBanner, [
        'title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title'),
        'description' => dockFixtureRegion('description', 'Page description', '#main h1:first-of-type', 'main-title'),
        'content' => dockFixtureRegion('content', 'Page content', '#main .content-component:first-of-type', 'main-content'),
    ]);

    renderDockFixture('not-cached', array_replace($baseBanner, ['html_cached' => false, 'cached_at' => null]), [
        'title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title'),
    ]);

    renderDockFixture('long-metadata', array_replace($baseBanner, [
        'page' => str_repeat('Quarterly investor relations and governance briefing ', 4),
        'updated_by' => str_repeat('Alexandria Montgomery-Fitzwilliam ', 3),
    ]), [
        'title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title'),
    ]);

    renderDockFixture(
        'cookie-bar',
        $baseBanner,
        ['title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title')],
        '<div id="cookie-consent" style="position:fixed;left:0;right:0;bottom:0;height:72px;background:#000;color:#fff;z-index:999999;display:flex;align-items:center;padding:0 16px;">We use cookies. <button type="button">Accept</button></div>',
    );

    renderDockFixture(
        'debug-bar',
        $baseBanner,
        ['title' => dockFixtureRegion('title', 'Page title', '#main h1:first-of-type', 'main-title')],
        '<div id="phpdebugbar" style="position:fixed;left:0;right:0;bottom:0;height:40px;background:#1f2937;color:#fff;z-index:999998;">Debugbar</div>',
    );

    foreach (['zero-regions', 'one-region', 'contents-regions', 'many-regions', 'not-cached', 'long-metadata', 'cookie-bar', 'debug-bar'] as $fixture) {
        expect(file_exists(dockFixtureOutputDirectory() . '/' . $fixture . '.html'))->toBeTrue();
    }
});
