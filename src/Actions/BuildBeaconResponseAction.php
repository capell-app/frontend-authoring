<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Users\ResolveAdminLocaleForUserAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\LoadSiteDomainFromUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\FrontendAuthoring\Http\Requests\BeaconRequest;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static JsonResponse run(BeaconRequest $request)
 */
final class BuildBeaconResponseAction
{
    use AsFake;
    use AsObject;

    public function handle(BeaconRequest $request): JsonResponse
    {
        $data = [];
        $postedUrl = $this->postedUrl($request);
        $user = $request->user();

        // Anonymous/non-same-origin beacons must stay O(1) and never resolve page data.
        if ($postedUrl === null || ! $user instanceof AuthenticatableContract || ! $this->isSameOriginRequest($request) || ! $this->isPostedUrlSameOrigin($request, $postedUrl)) {
            return response()->json($data);
        }

        $resolvedSiteDomain = LoadSiteDomainFromUrlAction::run($postedUrl, sites: SiteLoader::getSites());

        if (! is_array($resolvedSiteDomain)) {
            return response()->json([
                'message' => 'Not Found',
            ], 404);
        }

        [$siteDomain, $url] = $resolvedSiteDomain;

        if (config('permission.teams')) {
            return PermissionTeamContext::run(
                SiteAccess::forActor($user)->isGlobal() ? null : $siteDomain->site_id,
                fn (): JsonResponse => $this->buildAuthoringResponse($user, $siteDomain, $url),
                $user instanceof Model ? $user : null,
            );
        }

        return $this->buildAuthoringResponse($user, $siteDomain, $url);
    }

    /**
     * Signed-in staff get `staff: true`, so the browser keeps asking on later pages, where their
     * rights may differ. When they may update this page they also get the editor link for the one
     * small "Edit this page" button the beacon script adds. No page data is sent, and anyone who
     * is not staff gets an empty response, which tells the browser to stop asking in that tab.
     */
    private function buildAuthoringResponse(AuthenticatableContract $user, SiteDomain $siteDomain, string $url): JsonResponse
    {
        if (! $this->isAdminUser($user) || config('capell-frontend-authoring.enabled') !== true) {
            return response()->json([]);
        }

        $pageable = $this->resolveEditablePageUrl($siteDomain, $url)?->pageable;

        if (! $pageable instanceof Pageable || ! $pageable instanceof Model || ! Gate::forUser($user)->allows('update', $pageable)) {
            return response()->json(['staff' => true]);
        }

        $editUrl = $pageable instanceof Page
            ? ResolvePageEditorProviderAction::run($pageable)['url']
            : GetEditPageResourceUrlAction::run($pageable);

        if (! is_string($editUrl) || $editUrl === '') {
            return response()->json(['staff' => true]);
        }

        return response()->json([
            'staff' => true,
            'edit' => [
                'url' => $editUrl,
                // The page is in the visitors' language, the button in the one this person chose for the admin.
                'label' => __('capell-frontend-authoring::authoring.edit_this_page', locale: ResolveAdminLocaleForUserAction::run($user instanceof Model ? $user : null)),
            ],
        ]);
    }

    private function resolveEditablePageUrl(SiteDomain $siteDomain, string $url): ?PageUrl
    {
        $pageUrl = PageUrl::withoutEvents(
            fn (): ?PageUrl => PageUrl::query()
                ->with(['pageable'])
                ->where('site_id', $siteDomain->site_id)
                ->where('language_id', $siteDomain->language_id)
                ->where('url', $url)
                ->enabled()
                ->first(),
        );

        return $pageUrl instanceof PageUrl ? $pageUrl : null;
    }

    private function isSameOriginRequest(BeaconRequest $request): bool
    {
        $secFetchSite = $request->headers->get('Sec-Fetch-Site');
        if (is_string($secFetchSite) && $secFetchSite !== '') {
            return $secFetchSite === 'same-origin' || $secFetchSite === 'none';
        }

        $origin = $request->headers->get('Origin');
        if (! is_string($origin) || $origin === '') {
            return true;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);
        if (! is_string($originHost) || $originHost === '') {
            return false;
        }

        $originScheme = parse_url($origin, PHP_URL_SCHEME);
        $originPort = parse_url($origin, PHP_URL_PORT);

        return is_string($originScheme)
            && $this->originsMatch($originScheme, $originHost, is_int($originPort) ? $originPort : null, $request);
    }

    private function isPostedUrlSameOrigin(BeaconRequest $request, string $postedUrl): bool
    {
        $scheme = parse_url($postedUrl, PHP_URL_SCHEME);
        $host = parse_url($postedUrl, PHP_URL_HOST);
        $port = parse_url($postedUrl, PHP_URL_PORT);

        if (! is_string($scheme) || ! is_string($host) || ! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return $this->originsMatch($scheme, $host, is_int($port) ? $port : null, $request);
    }

    private function originsMatch(string $scheme, string $host, ?int $port, BeaconRequest $request): bool
    {
        return $scheme === $request->getScheme()
            && strcasecmp($host, $request->getHost()) === 0
            && $this->normalisePort($scheme, $port) === $this->normalisePort(
                $request->getScheme(),
                is_numeric($request->getPort()) ? (int) $request->getPort() : null,
            );
    }

    private function normalisePort(string $scheme, ?int $port): int
    {
        if ($port !== null) {
            return $port;
        }

        return $scheme === 'https' ? 443 : 80;
    }

    private function postedUrl(BeaconRequest $request): ?string
    {
        $url = $request->validated('url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function isAdminUser(AuthenticatableContract $user): bool
    {
        $checker = resolve(AdminAccessCheckerInterface::class);

        return $checker->isAdmin($user);
    }
}
