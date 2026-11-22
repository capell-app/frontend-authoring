<?php

declare(strict_types=1);

use Capell\FrontendAuthoring\Health\FrontendAuthoringHealthCheck;

it('keeps diagnostic identities while naming checks by package and purpose', function (): void {
    $results = FrontendAuthoringHealthCheck::runDiagnostics();
    $existingIds = [
        'legacy.frontend.authoring.beacon.route',
        'legacy.frontend.authoring.service.bindings',
        'legacy.frontend.authoring.configuration',
        'legacy.frontend.authoring.signing.secret',
        'frontend-authoring.frontend.hook',
    ];

    expect($results)->not->toBeEmpty();

    foreach ($results as $result) {
        expect($result->label)->toStartWith('Frontend Authoring: ')
            ->not->toMatch('/morph|contributor|registry|binding|runtime surfaces/i');
        expect($existingIds)->toContain($result->id);
    }
});
