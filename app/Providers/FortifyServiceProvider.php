<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Middleware\RequireFactorConfirmationMiddleware;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasskeyLoginResponse;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * Configures Laravel Fortify authentication views, actions, and rate limiting.
 */
/**
 * Registers Fortify views, actions, and authentication rate limiting.
 */
class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        $this->app->bind(FortifyPasswordResetLinkController::class, PasswordResetLinkController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureTwoFactorConfirmation();
    }

    /**
     * Guard the second-factor routes and record a passkey confirmation or a first authenticator confirmation.
     */
    private function configureTwoFactorConfirmation(): void
    {
        $this->app->booted(static function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (RequireFactorConfirmationMiddleware::ROUTES as $name) {
                $routes->getByName($name)?->middleware(RequireFactorConfirmationMiddleware::class);
            }
        });

        // Inertia DevTools never records the seed or the recovery codes. Decided per request from the
        // matched route, so it holds with cached routes and wherever Fortify mounts them.
        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            if (in_array($event->route->getName(), RequireFactorConfirmationMiddleware::SECRET_ROUTES, true)) {
                $path = $event->request->decodedPath(); // What Request::is() matches, also for a percent-encoded path.
                $except = (array) config('inertia.devtools.except', []);
                if (! in_array($path, $except, true)) {
                    config(['inertia.devtools.except' => [...$except, $path]]);
                }
            }
        });
        Event::listen(TwoFactorAuthenticationConfirmed::class, static function (TwoFactorAuthenticationConfirmed $event): void {
            if (request()->hasSession() && $event->user instanceof User) {
                RequireFactorConfirmationMiddleware::rememberNewAuthenticator(request(), $event->user);
            }
        });
        Event::listen(PasskeyVerified::class, static function (PasskeyVerified $event): void {
            // Only a confirmation started from a challenge page counts, and only for that page's change.
            if (request()->routeIs('passkey.confirm') && request()->hasSession() && $event->user instanceof User) {
                RequireFactorConfirmationMiddleware::confirm(request(), $event->user, request()->input('challenge'));
            }
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::authenticateUsing(static function (Request $request): ?User {
            $user = User::query()->where(Fortify::username(), (string) $request->string(Fortify::username()))
                ->where('is_active', true)->first();

            return $user instanceof User && Hash::check((string) $request->string('password'), $user->getAuthPassword())
                ? $user
                : null;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            $securitySettings = app(ProjectSettingsService::class)->security();

            return Inertia::render('auth/login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'canRegister' => Features::enabled(Features::registration())
                    && $securitySettings->isRegistrationEnabled(),
                'canManagePasskeys' => Features::canManagePasskeys(),
                'canUseOidc' => $securitySettings->isOidcLoginAvailable(),
                'oidcButtonLabel' => $securitySettings->oidcButtonLabel(),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(function () {
            if (! Features::enabled(Features::registration())
                || ! app(ProjectSettingsService::class)->security()->isRegistrationEnabled()) {
                abort(403);
            }

            return Inertia::render('auth/register');
        });

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(function () {
            $canManagePasskeys = Features::canManagePasskeys();
            $user = auth()->user();

            return Inertia::render('auth/confirm-password', [
                'canManagePasskeys' => $canManagePasskeys,
                'hasPasskeys' => $canManagePasskeys
                    && $user !== null
                    && $user->hasPasskeysEnabled(),
            ]);
        });
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Fortify keys on the matched account: a database collation finds one account under many spellings.
        RateLimiter::for('login', function (Request $request) {
            $maxAttempts = app(ProjectSettingsService::class)->security()->loginMaxAttempts();

            return Limit::perMinute($maxAttempts)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
        });

        // Key on IP only — client-supplied credential ids must not partition the bucket (#272).
        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('auth-sensitive', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->ip());
        });
    }
}
