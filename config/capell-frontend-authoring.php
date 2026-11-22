<?php

declare(strict_types=1);
use Illuminate\Support\Env;

return [
    'enabled' => Env::get('CAPELL_FRONTEND_AUTHORING', true),

    'workflow' => [
        'require_approval' => Env::get('CAPELL_FRONTEND_AUTHORING_REQUIRE_APPROVAL', false),
        'workspace_name' => Env::get('CAPELL_FRONTEND_AUTHORING_WORKSPACE_NAME', 'Inline editor changes'),
    ],

    'selectors' => [
        'page_title' => '#main h1:first-of-type',
        // A meta description has no element of its own. Leave null to share the page title's control.
        'meta_description' => null,
        'page_content' => '#main .content-component:first-of-type',
    ],

];
