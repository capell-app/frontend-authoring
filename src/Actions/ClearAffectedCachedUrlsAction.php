<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\HtmlCache\Actions\ClearCachedUrlAction;
use Capell\HtmlCache\Models\CachedModelUrl;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static int run(Model $model, array<int, string> $urls, string $currentUrl)
 */
class ClearAffectedCachedUrlsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $urls
     */
    public function handle(Model $model, array $urls, string $currentUrl): int
    {
        $cleared = 0;

        // One query for every URL's cached row instead of one per URL.
        $cachedUrls = CachedModelUrl::query()
            ->where('cacheable_type', $model->getMorphClass())
            ->where('cacheable_id', $model->getKey())
            ->whereIn('url_hash', array_map(CachedModelUrl::hashUrl(...), $urls))
            ->get()
            ->keyBy('url_hash');

        foreach ($urls as $url) {
            $cachedUrl = $cachedUrls->get(CachedModelUrl::hashUrl($url));

            if (ClearCachedUrlAction::run(
                url: $cachedUrl ?? $url,
                refresh: config('capell-admin.auto_refresh_cache') === true || $url === $currentUrl,
            )) {
                $cleared++;
            }
        }

        return $cleared;
    }
}
