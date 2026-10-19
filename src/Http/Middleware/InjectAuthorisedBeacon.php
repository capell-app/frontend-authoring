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
            || ! is_string($content)) {
            return $response;
        }

        $position = strripos($content, '</body>');
        if ($position === false) {
            // HTML minification may omit document end tags. Keep fragments out.
            if (preg_match('/\A\s*(?:<!doctype\s+html(?:\s|>)|<html(?:\s|>))/i', $content) !== 1) {
                return $response;
            }

            $position = strripos($content, '</html>');
            if ($position === false) {
                $position = strlen($content);
            }
        }

        $script = $this->hook->renderForUser($userResolver());

        if ($script === '') {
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
