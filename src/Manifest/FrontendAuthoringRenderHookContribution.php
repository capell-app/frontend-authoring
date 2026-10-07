<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionRenderHook;
use Override;

final class FrontendAuthoringRenderHookContribution implements ExtensionContribution, RegistersExtensionRenderHook
{
    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
