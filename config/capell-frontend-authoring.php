<?php

declare(strict_types=1);

use Illuminate\Support\Env;

return [
    'enabled' => Env::get('CAPELL_FRONTEND_AUTHORING', true),
];
