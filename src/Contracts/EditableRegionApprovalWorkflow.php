<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Contracts;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

interface EditableRegionApprovalWorkflow
{
    public function supports(Model $record): bool;

    /**
     * @param  Closure(Model): void  $applyValue
     */
    public function saveForApproval(
        Model $record,
        Authenticatable $actor,
        string $currentUrl,
        Closure $applyValue,
    ): string;
}
