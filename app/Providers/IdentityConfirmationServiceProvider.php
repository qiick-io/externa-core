<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Http\Middleware\GuardDelegatedAccessMiddleware;
use App\Http\Middleware\GuardFactorChangeMiddleware;
use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Models\User;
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
            // After the identity confirmation, which the loop above attached first.
            foreach (GuardFactorChangeMiddleware::ROUTES as $name) {
                $routes->getByName($name)?->middleware(GuardFactorChangeMiddleware::class);
            }
            foreach (GuardDelegatedAccessMiddleware::ROUTES as $name) {
                $routes->getByName($name)?->middleware(GuardDelegatedAccessMiddleware::class);
            }
        });

        // GuardFactorChangeMiddleware refuses a repeated confirmation, so this is a first enrollment.
        Event::listen(TwoFactorAuthenticationConfirmed::class, function (TwoFactorAuthenticationConfirmed $event): void {
            if (request()->hasSession() && $event->user instanceof User) {
                app(SensitiveIdentityActionService::class)->rememberNewAuthenticator(request(), $event->user);
            }
        });
        Event::listen(RecoveryCodeReplaced::class, function (): void {
            if (request()->routeIs('two-factor.login.store') && request()->hasSession()) {
                request()->session()->put('identity_confirmation.recovered', true);
            }
        });
    }
}
