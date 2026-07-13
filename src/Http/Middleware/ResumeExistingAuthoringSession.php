<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;
use UnexpectedValueException;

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
            $response = $next($request);

            if (! $response instanceof Response) {
                throw new UnexpectedValueException('Authoring session middleware must return an HTTP response.');
            }

            return $response;
        }

        $response = $this->startSession->handle($request, $next);

        if (! $response instanceof Response) {
            throw new UnexpectedValueException('Session middleware must return an HTTP response.');
        }

        return $response;
    }
}
