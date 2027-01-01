<?php

declare(strict_types=1);

return [
    'edit_this_page' => 'Edit this page',
    'health' => [
        'beacon_route' => [
            'failed' => 'The admin beacon route is not registered.',
            'label' => 'Frontend Authoring: editing link route registered',
            'passed' => 'The admin beacon route is registered.',
            'remediation' => 'Ensure FrontendAuthoringServiceProvider loads the package routes.',
        ],
        'configuration' => [
            'failed' => 'The capell-frontend-authoring configuration is not loaded.',
            'label' => 'Frontend Authoring: settings loaded',
            'passed' => 'The capell-frontend-authoring.enabled flag is readable.',
            'remediation' => 'Ensure FrontendAuthoringServiceProvider merges the package configuration.',
        ],
        'frontend_hook' => [
            'failed' => [
                'frontend_missing' => 'The Frontend package is not installed, so the Edit this page button cannot be added to public pages.',
                'inline_beacon' => 'The installed Frontend package still adds its own beacon to public pages, so the Edit this page button is switched off to avoid two beacons.',
                'page_data_missing' => 'The installed Frontend package has no page data component to check, so the Edit this page button is switched off.',
            ],
            'label' => 'Frontend Authoring: Edit this page button attached to public pages',
            'passed' => 'The installed Frontend package supports the Edit this page button.',
            'remediation' => 'Update Capell Frontend and Frontend Authoring together, then reload the application.',
        ],
    ],
];
