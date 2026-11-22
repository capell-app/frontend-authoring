<?php

declare(strict_types=1);

use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Illuminate\Support\Facades\File;

function frontendInstallWithPageData(?string $contents): string
{
    $path = sys_get_temp_dir() . '/capell-frontend-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($path . '/resources/views/components');

    if ($contents !== null) {
        File::put($path . '/resources/views/components/page-data.blade.php', $contents);
    }

    return $path;
}

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir() . '/capell-frontend-*') ?: [] as $path) {
        File::deleteDirectory($path);
    }
});

it('accepts a Frontend whose page data component is inert', function (): void {
    expect(CoreBeaconCompatibility::incompatibilityFor(frontendInstallWithPageData('{{-- inert --}}')))->toBeNull();
});

it('names the reason when the Frontend still inlines its own beacon', function (string $contents): void {
    expect(CoreBeaconCompatibility::incompatibilityFor(frontendInstallWithPageData($contents)))->toBe(CoreBeaconCompatibility::INLINE_BEACON);
})->with([
    'beacon data' => ['<script>window.beaconData = {}</script>'],
    'fetch call' => ["<script>fetch('/beacon')</script>"],
]);

it('names the reason when the Frontend or its page data component is missing', function (): void {
    expect(CoreBeaconCompatibility::incompatibilityFor(null))->toBe(CoreBeaconCompatibility::FRONTEND_MISSING)
        ->and(CoreBeaconCompatibility::incompatibilityFor(frontendInstallWithPageData(null)))->toBe(CoreBeaconCompatibility::PAGE_DATA_MISSING);
});

it('is compatible with the installed Frontend', function (): void {
    expect(CoreBeaconCompatibility::incompatibility())->toBeNull()
        ->and(CoreBeaconCompatibility::supportsPackageHook())->toBeTrue();
});
