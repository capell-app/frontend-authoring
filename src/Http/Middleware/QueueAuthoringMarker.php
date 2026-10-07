<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Http\Middleware;

use Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class QueueAuthoringMarker
{
    public function __construct(
        private readonly AuthoringMarkerEligibility $eligibility,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->cookies->has(AuthoringMarker::COOKIE)) {
            return $response;
        }

        $user = $request->user();

        if ($user === null || ! $this->eligibility->isEligible($user)) {
            return $response;
        }

        AuthoringMarker::queue();

        return $response;
    }
}
