<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Listeners;

use Capell\FrontendAuthoring\Support\AuthoringMarker;

final class ForgetAuthoringMarkerOnLogout
{
    public function handle(): void
    {
        AuthoringMarker::forget();
    }
}
