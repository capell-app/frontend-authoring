<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Throwable;

final class AuthoringMarker
{
    public const string COOKIE = 'capell_authoring';

    public static function queue(): void
    {
        try {
            Cookie::queue(Cookie::make(
                name: self::COOKIE,
                value: '1',
                minutes: 0,
                path: '/',
                secure: self::isSecure(),
                httpOnly: false,
                raw: false,
                sameSite: 'lax',
            ));
        } catch (Throwable) {
        }
    }

    public static function forget(): void
    {
        try {
            Cookie::queue(Cookie::make(
                name: self::COOKIE,
                value: '',
                minutes: -2628000,
                path: '/',
                secure: self::isSecure(),
                httpOnly: false,
                raw: false,
                sameSite: 'lax',
            ));
        } catch (Throwable) {
        }
    }

    private static function isSecure(): bool
    {
        try {
            $request = app()->make('request');
        } catch (Throwable) {
            $request = null;
        }

        return $request instanceof Request && $request->isSecure();
    }
}
