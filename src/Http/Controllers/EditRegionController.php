<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Http\Controllers;

use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\FrontendAuthoring\Actions\ValidateEditableRegionPayloadAction;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Capell\FrontendAuthoring\Support\EditorSurfaceRegistry;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;

class EditRegionController extends BaseController
{
    public function __invoke(Request $request, string $payload): View|Response
    {
        $user = $request->user();
        abort_unless($user instanceof AuthenticatableContract, 403);
        $regionPayload = resolve(EditableRegionSigner::class)->decode($payload);

        if (config('permission.teams')) {
            return PermissionTeamContext::run(
                SiteAccess::forActor($user)->isGlobal() ? null : $regionPayload->siteId,
                // Nested Livewire components must render inside the site team.
                fn (): Response => new Response($this->renderRegion($request, $regionPayload)->render()),
                $user instanceof Model ? $user : null,
            );
        }

        return $this->renderRegion($request, $regionPayload);
    }

    private function renderRegion(Request $request, EditableRegionPayloadData $payload): View
    {
        $user = $this->authorizeAdmin($request);

        $region = ValidateEditableRegionPayloadAction::run($payload, $user);

        return resolve(EditorSurfaceRegistry::class)
            ->surface($region->surface)
            ->render($region, $user);
    }

    private function authorizeAdmin(Request $request): AuthenticatableContract
    {
        $user = $request->user();

        abort_unless($user instanceof AuthenticatableContract, 403);
        abort_unless(resolve(AdminAccessCheckerInterface::class)->isAdmin($user), 403);

        return $user;
    }
}
