<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

/**
 * The messages the editor shell shows when a save request fails before the component can answer
 * (an expired session, a server error, no connection, or a refusal that needs the page editor). Plain text only: nothing here names a
 * record, field or selector.
 */
final class EditorSaveFailureMessages
{
    /** @return array<string, string> */
    public static function all(): array
    {
        $messages = [
            'session_expired' => __('capell-frontend-authoring::authoring.save_failures.session_expired'),
            'server_error' => __('capell-frontend-authoring::authoring.save_failures.server_error'),
            'unreachable' => __('capell-frontend-authoring::authoring.save_failures.unreachable'),
            'forbidden' => __('capell-frontend-authoring::authoring.save_failures.forbidden'),
            'rejected' => __('capell-frontend-authoring::authoring.save_failures.rejected'),
            'needs_page_editor' => __('capell-frontend-authoring::authoring.needs_page_editor'),
        ];

        return array_map(fn (mixed $message): string => is_string($message) ? $message : '', $messages);
    }
}
