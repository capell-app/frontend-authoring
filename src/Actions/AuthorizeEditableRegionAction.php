<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static bool run(AuthenticatableContract $user, EditableRegionPayloadData $payload, ?PageUrl $pageUrl = null)
 */
class AuthorizeEditableRegionAction
{
    use AsFake;
    use AsObject;

    public function handle(AuthenticatableContract $user, EditableRegionPayloadData $payload, ?PageUrl $pageUrl = null): bool
    {
        return $this->handleMany($user, [$payload], $pageUrl)[0] ?? false;
    }

    /**
     * @param  list<EditableRegionPayloadData>  $payloads
     * @return list<bool>
     */
    public function handleMany(AuthenticatableContract $user, array $payloads, ?PageUrl $pageUrl = null): array
    {
        $authorise = fn (): array => array_values(array_map(
            fn (EditableRegionPayloadData $payload): bool => (! $pageUrl instanceof PageUrl || $this->payloadMatchesPageUrl($payload, $pageUrl))
                    && $this->allowsEditing($user, $payload, $pageUrl),
            $payloads,
        ));

        if ($pageUrl instanceof PageUrl && config('permission.teams')) {
            return PermissionTeamContext::run(
                SiteAccess::forActor($user)->isGlobal() ? null : $pageUrl->site_id,
                $authorise,
                $user instanceof Model ? $user : null,
            );
        }

        return $authorise();
    }

    private function allowsEditing(AuthenticatableContract $user, EditableRegionPayloadData $payload, ?PageUrl $pageUrl): bool
    {
        foreach ($payload->permissions as $permission) {
            if (! Gate::forUser($user)->allows($permission, [$pageUrl, $payload])) {
                return false;
            }
        }

        if (Gate::forUser($user)->allows('frontend-authoring.edit', [$pageUrl, $payload])) {
            return true;
        }

        $pageable = $pageUrl?->pageable;

        return $pageable instanceof Model
            && (
                Gate::forUser($user)->allows('editContent', $pageable)
                || Gate::forUser($user)->allows('update', $pageable)
            );
    }

    private function payloadMatchesPageUrl(EditableRegionPayloadData $payload, PageUrl $pageUrl): bool
    {
        return $payload->pageUrlId === (int) $pageUrl->getKey()
            && $payload->siteId === (int) $pageUrl->site_id
            && $payload->languageId === (int) $pageUrl->language_id
            && $payload->regionKey !== '';
    }
}
