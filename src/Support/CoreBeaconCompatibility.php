<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Composer\InstalledVersions;

final class CoreBeaconCompatibility
{
    public static function supportsPackageHook(): bool
    {
        if (! class_exists(FrontendHookRegistrar::class)) {
            return false;
        }

        $frontendPath = InstalledVersions::getInstallPath('capell-app/frontend');

        if (! is_string($frontendPath) || $frontendPath === '') {
            return false;
        }

        $pageDataPath = $frontendPath . '/resources/views/components/page-data.blade.php';

        if (! is_file($pageDataPath)) {
            return false;
        }

        // capell-security-scan: local-stream reads Core's page data file inside the installed Core package
        $contents = file_get_contents($pageDataPath);

        return is_string($contents)
            && ! str_contains($contents, 'window.beaconData')
            && ! str_contains($contents, 'fetch(');
    }
}
