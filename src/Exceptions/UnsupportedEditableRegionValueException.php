<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class UnsupportedEditableRegionValueException extends HttpException
{
    public function __construct()
    {
        parent::__construct(422, __('capell-frontend-authoring::authoring.unsupported_field_value'));
    }

    public function render(Request $request): Response|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], $this->getStatusCode());
        }

        return response($this->getMessage(), $this->getStatusCode(), ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
