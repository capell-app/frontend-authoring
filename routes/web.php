<?php

declare(strict_types=1);

use Capell\FrontendAuthoring\Http\Controllers\BeaconController;
use Capell\FrontendAuthoring\Http\Controllers\EditRegionController;
use Capell\FrontendAuthoring\Http\Middleware\ResumeExistingAuthoringSession;
use Capell\FrontendAuthoring\Http\Middleware\SignOwnerInAtAdmin;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::name('capell-frontend.')
    ->group(function (): void {
        Route::post('beacon', BeaconController::class)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                ResumeExistingAuthoringSession::class,
                'frontend.activity',
                'throttle:60,1',
            ])
            ->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class])
            ->name('beacon');

        Route::get('authoring/regions/{payload}', EditRegionController::class)
            ->middleware(['web', SignOwnerInAtAdmin::class, 'auth', 'signed'])
            ->name('authoring.edit');
    });
