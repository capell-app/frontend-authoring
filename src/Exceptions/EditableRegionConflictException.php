<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class EditableRegionConflictException extends HttpException
{
    public function __construct()
    {
        $message = __('capell-frontend-authoring::authoring.edit_conflict');

        parent::__construct(409, is_string($message) ? $message : 'This content changed after the editor was opened.');
    }
}
