<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Http\Middleware;

use Capell\FrontendAuthoring\Support\RenderHooks\RegisterBeaconHook;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class InjectAuthorisedBeacon
{
    public function __construct(private RegisterBeaconHook $hook) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Core deliberately anonymises the request while rendering cacheable pages.
        // Retain the resolver, and consult the session only after web has run.
        $userResolver = $request->getUserResolver();
        $response = $next($request);
        $content = $response->getContent();

        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200
            || ! str_contains($response->headers->get('Content-Type', ''), 'text/html')
            || ! is_string($content) || stripos($content, '</body>') === false) {
            return $response;
        }

        $script = $this->hook->renderForUser($userResolver());

        $position = strripos($content, '</body>');

        if ($script === '' || $position === false) {
            return $response;
        }

        if (! str_contains($content, $script)) {
            $response->setContent(substr_replace($content, $script, $position, 0));
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->remove('X-Frontend-Cache');
        $response->headers->remove('ETag');
        $response->headers->remove('Last-Modified');
        $response->headers->remove('Content-Length');

        return $response;
    }
}
