<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface AuthoringMarkerEligibility
{
    public function isEligible(Authenticatable $user): bool;
}
