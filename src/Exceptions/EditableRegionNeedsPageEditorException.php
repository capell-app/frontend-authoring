<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The edit has to go to review, but the approval workflow will not take it from
 * this person, so it is refused and they are sent to the page editor instead.
 */
final class EditableRegionNeedsPageEditorException extends HttpException
{
    public function __construct()
    {
        $message = __('capell-frontend-authoring::authoring.needs_page_editor');

        parent::__construct(403, is_string($message) ? $message : 'Changes to this page need review. Edit it in the page editor and submit it for review there.');
    }
}
