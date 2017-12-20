<?php

declare(strict_types=1);

it('ships only the English source locale', function (): void {
    expect(is_dir(__DIR__ . '/../../resources/lang/en'))->toBeTrue()
        ->and(is_dir(__DIR__ . '/../../resources/lang/es'))->toBeFalse();
});
