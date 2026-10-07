<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\AdminPanelExtender;
use Capell\FrontendAuthoring\Http\Middleware\QueueAuthoringMarker;
use Filament\Panel;
use Override;

final class AuthoringMarkerPanelExtender implements AdminPanelExtender
{
    #[Override]
    public function extend(Panel $panel): void
    {
        $panel->authMiddleware([QueueAuthoringMarker::class], isPersistent: true);
    }
}
