<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Composer\InstalledVersions;

final class CoreBeaconCompatibility
{
    public const string FRONTEND_MISSING = 'frontend_missing';

    public const string PAGE_DATA_MISSING = 'page_data_missing';

    public const string INLINE_BEACON = 'inline_beacon';

    public static function supportsPackageHook(): bool
    {
        return self::incompatibility() === null;
    }

    /**
     * Why the beacon hook cannot be registered, or null when it can. The reason is surfaced by the
     * health check and the boot log so a missing button is never silent.
     */
    public static function incompatibility(): ?string
    {
        if (! class_exists(FrontendHookRegistrar::class)) {
            return self::FRONTEND_MISSING;
        }

        return self::incompatibilityFor(InstalledVersions::getInstallPath('capell-app/frontend'));
    }

    /**
     * The same check against an explicit Frontend install path.
     */
    public static function incompatibilityFor(?string $frontendPath): ?string
    {
        if (! is_string($frontendPath) || $frontendPath === '') {
            return self::FRONTEND_MISSING;
        }

        $pageDataPath = $frontendPath . '/resources/views/components/page-data.blade.php';

        if (! is_file($pageDataPath)) {
            return self::PAGE_DATA_MISSING;
        }

        // capell-security-scan: local-stream reads Core's page data file inside the installed Core package
        $contents = file_get_contents($pageDataPath);

        if (! is_string($contents)) {
            return self::PAGE_DATA_MISSING;
        }

        // A Frontend that still inlines its own beacon would run beside this package's hook.
        return str_contains($contents, 'window.beaconData') || str_contains($contents, 'fetch(')
            ? self::INLINE_BEACON
            : null;
    }
}
