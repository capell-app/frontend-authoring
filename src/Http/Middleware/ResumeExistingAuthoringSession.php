<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

final readonly class ResumeExistingAuthoringSession
{
    public function __construct(
        private StartSession $startSession,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookieName = config('session.cookie');
        $cookieValue = is_string($cookieName) && $cookieName !== ''
            ? $request->cookies->get($cookieName)
            : null;

        if (! is_string($cookieValue) || $cookieValue === '') {
            return $next($request);
        }

        return $this->startSession->handle($request, $next);
    }
}
