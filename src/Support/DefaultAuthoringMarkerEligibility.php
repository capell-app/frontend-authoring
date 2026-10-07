<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class DefaultAuthoringMarkerEligibility implements AuthoringMarkerEligibility
{
    #[Override]
    public function isEligible(Authenticatable $user): bool
    {
        if (! $user instanceof FilamentUser) {
            return false;
        }

        foreach (Filament::getPanels() as $panel) {
            if ($user->canAccessPanel($panel instanceof Panel ? $panel : Panel::make())) {
                return true;
            }
        }

        return false;
    }
}
