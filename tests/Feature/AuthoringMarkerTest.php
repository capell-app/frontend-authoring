<?php

declare(strict_types=1);

use Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility;
use Capell\FrontendAuthoring\Http\Middleware\QueueAuthoringMarker;
use Capell\FrontendAuthoring\Support\AuthoringMarker;
use Capell\FrontendAuthoring\Support\DefaultAuthoringMarkerEligibility;
use Capell\Tests\Fixtures\Models\User;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cookie\CookieJar;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

afterEach(function (): void {
    Cookie::unqueue(AuthoringMarker::COOKIE);
});

it('queues an unencrypted host-only secure lax session marker', function (): void {
    config()->set('session.lifetime', 45);

    Route::get('/authoring-marker-test', function (): Response {
        AuthoringMarker::queue();

        return response('ok');
    });

    $response = $this->get('https://example.test/authoring-marker-test');
    $cookie = Cookie::queued(AuthoringMarker::COOKIE);

    expect($cookie)->not->toBeNull()
        ->and($cookie?->getValue())->toBe('1')
        ->and($cookie?->getPath())->toBe('/')
        ->and($cookie?->getDomain())->toBeNull()
        ->and($cookie?->isSecure())->toBeTrue()
        ->and($cookie?->isHttpOnly())->toBeFalse()
        ->and($cookie?->getSameSite())->toBe('lax')
        ->and($cookie?->getExpiresTime())->toBe(0)
        ->and((string) $cookie)->not->toContain('expires=')
        ->and((string) $cookie)->not->toContain('max-age=')
        ->and(resolve(EncryptCookies::class)->isDisabled(AuthoringMarker::COOKIE))->toBeTrue();
});

it('queues deletion of the marker on logout', function (): void {
    AuthoringMarker::queue();

    Event::dispatch(new Logout('web', User::factory()->create()));

    $cookie = Cookie::queued(AuthoringMarker::COOKIE);

    expect($cookie)->not->toBeNull()
        ->and($cookie?->getValue())->toBe('')
        ->and($cookie?->getPath())->toBe('/')
        ->and($cookie?->getDomain())->toBeNull()
        ->and($cookie?->getExpiresTime())->toBeLessThan(Date::now()->getTimestamp());
});

it('does not mark a user who cannot access any Filament panel', function (): void {
    $user = User::factory()->create();

    expect(resolve(DefaultAuthoringMarkerEligibility::class)->isEligible($user))->toBeFalse();

    expect(Cookie::queued(AuthoringMarker::COOKIE))->toBeNull();
});

it('marks a user who can access a Filament panel', function (): void {
    $panel = Panel::make()->id('authoring-test')->path('authoring-test');
    filament()->registerPanel($panel);
    $user = new class extends User implements FilamentUser
    {
        public function canAccessPanel(Panel $panel): bool
        {
            return $panel->getId() === 'authoring-test';
        }
    };

    expect(resolve(AuthoringMarkerEligibility::class)->isEligible($user))->toBeTrue();

    expect(Cookie::queued(AuthoringMarker::COOKIE))->toBeNull();
});

it('queues the marker only after panel authentication and skips an existing cookie', function (): void {
    $user = User::factory()->create();
    $eligibility = Mockery::mock(AuthoringMarkerEligibility::class);
    $eligibility->expects('isEligible')->once()->with($user)->andReturnTrue();
    $request = Request::create('/admin', 'GET');
    app()->instance('request', $request);
    $request->setUserResolver(static fn (): User => $user);

    expect($request->cookies->has(AuthoringMarker::COOKIE))->toBeFalse()
        ->and($request->user())->toBe($user);

    resolve(QueueAuthoringMarker::class, ['eligibility' => $eligibility])->handle(
        $request,
        static fn (): Response => response('admin'),
    );

    expect(Cookie::queued(AuthoringMarker::COOKIE)?->getValue())->toBe('1');

    Cookie::unqueue(AuthoringMarker::COOKIE);
    $request->cookies->set(AuthoringMarker::COOKIE, '1');

    resolve(QueueAuthoringMarker::class, ['eligibility' => $eligibility])->handle(
        $request,
        static fn (): Response => response('admin'),
    );

    expect(Cookie::queued(AuthoringMarker::COOKIE))->toBeNull();
});

it('does not throw when marker listeners run without a request or cookie jar', function (): void {
    $request = app()->bound('request') ? app()->make('request') : null;
    $cookieJar = app()->bound('cookie') ? app()->make(CookieJar::class) : null;

    try {
        app()->forgetInstance('request');
        Cookie::clearResolvedInstance();
        app()->instance('cookie', null);

        expect(static function (): void {
            AuthoringMarker::queue();
        })->not->toThrow(Throwable::class)
            ->and(static function (): void {
                AuthoringMarker::forget();
            })->not->toThrow(Throwable::class)
            ->and(static function (): void {
                Event::dispatch(new Logout('web', new User));
            })->not->toThrow(Throwable::class);
    } finally {
        if ($request !== null) {
            app()->instance('request', $request);
        }

        if ($cookieJar !== null) {
            app()->instance('cookie', $cookieJar);
        }

        Cookie::clearResolvedInstance();
    }

});
