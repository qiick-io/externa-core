<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Http\Middleware\GuardDelegatedAccessMiddleware;
use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Services\Auth\IdentityConfirmationService;
use App\Services\Auth\SensitiveIdentityActionService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Qiick\Access\Contracts\StepUpProductContract;

/** Registers the application policy and the audit-covered sensitive route set. */
final class IdentityConfirmationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(StepUpProductContract::class, IdentityConfirmationService::class);
    }

    public function boot(): void
    {
        Route::aliasMiddleware('active-browser-user', EnsureActiveBrowserUserMiddleware::class);

        $this->app->booted(function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (SensitiveIdentityActionService::PROTECTED as $name) {
                $routes->getByName($name)?->middleware(RequireSensitiveIdentityMiddleware::class);
            }
            foreach (GuardDelegatedAccessMiddleware::ROUTES as $name) {
                $routes->getByName($name)?->middleware(GuardDelegatedAccessMiddleware::class);
            }
        });

        Event::listen(TwoFactorAuthenticationConfirmed::class, function (): void {
            if (request()->hasSession()) {
                request()->session()->put(SensitiveIdentityActionService::AUTHENTICATOR_CONFIRMED_AT, now()->unix());
            }
        });
        Event::listen(RecoveryCodeReplaced::class, function (): void {
            if (request()->routeIs('two-factor.login.store') && request()->hasSession()) {
                request()->session()->put('identity_confirmation.recovered', true);
            }
        });
    }
}
