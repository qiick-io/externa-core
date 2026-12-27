<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Models\User;
use App\Services\Auth\IdentityConfirmationOidcService;
use App\Services\Auth\LegacyOidcSubjectBridgeService;
use App\Services\Auth\OidcEmailOwnershipService;
use App\Services\Auth\OidcSignInService;
use App\Services\Auth\SsoRelinkingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Data\AuthenticatedIdentityData;
use Qiick\Oidc\Exceptions\InvalidCallbackException;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Http\Controllers\OidcCallbackController as PackageOidcCallbackController;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Qiick\Oidc\Services\OidcLoginService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Package callback with Externa's one-release dual read of `users.oidc_sub` (#827).
 *
 * Not behind `guest`: a signed-in SSO-only user may complete a step-up round trip started
 * by {@see OidcStepUpController}. Step-up requires the returned (issuer, subject) to belong
 * to the same user id stored in the session, and a fresh ID-token `auth_time`. Success stamps
 * {@see RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY}
 * (never Fortify's `auth.password_confirmed_at`) and returns to the intended page.
 * An ordinary (non-step-up) callback on an already signed-in session is refused without
 * switching the account.
 */
final class OidcCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        ProviderConfigurationRepositoryContract $configurationRepository,
        AuthorizationCodeFlowService $authorizationCodeFlow,
        LegacyOidcSubjectBridgeService $legacySubjectBridge,
        OidcEmailOwnershipService $emailOwnership,
        OidcSignInService $signIn,
        LoginResponseContract $loginResponse,
        SsoRelinkingService $links,
    ): Response {
        abort_unless($configurationRepository->isEnabled(), 404);

        if (app(IdentityConfirmationOidcService::class)->hasPendingAttempt($request)) {
            return app(IdentityConfirmationCallbackController::class)->complete($request, app(StepUpService::class));
        }

        $stepUp = $request->session()->pull(OidcStepUpController::SESSION_KEY);

        try {
            $identity = $authorizationCodeFlow->handleCallback($request);

            // Only a signed-in user who started from settings can relink.
            $actor = $request->user();
            if (! is_array($stepUp) && $actor instanceof User) {
                $email = $identity->claim('email');
                $isVerified = in_array($identity->claim('email_verified'), [true, 'true'], true);
                $linked = $links->completeSettingsLink(
                    $request,
                    $actor,
                    $identity->issuer,
                    $configurationRepository->configuration()->clientId,
                    $identity->subject,
                    $isVerified && is_string($email) ? $email : null,
                );

                return match ($linked) {
                    true => to_route('security.edit'),
                    false => to_route('security.edit')->withErrors(['email' => __('The SSO link request expired or is no longer available.')]),
                    null => redirect(Config::string('oidc.home', '/')),
                };
            }

            $secondFactorChallenge = $emailOwnership->authenticate($identity, function () use ($request, $identity, $stepUp, $signIn, $loginResponse, $legacySubjectBridge): ?Response {
                $legacySubjectBridge->promoteIfNeeded($identity);

                if (is_array($stepUp)) {
                    return $this->completeStepUp($request, $identity, $stepUp, app(OidcLoginService::class), $loginResponse);
                }

                return $signIn->login($request, $identity);
            });
        } catch (OidcException $exception) {
            return PackageOidcCallbackController::backToLogin($exception);
        }

        // Full SSO sign-in (no in-app 2FA challenge): stamp Sessions/Security recency only.
        if ($secondFactorChallenge === null && $request->hasSession()) {
            $this->stampSsoRecency($request);
        }

        return $secondFactorChallenge ?? $loginResponse->toResponse($request);
    }

    /**
     * Step-up: same linked subject as the starter, and a fresh IdP `auth_time`.
     *
     * @param  array{user_id?: mixed, started_at?: mixed}  $stepUp
     */
    private function completeStepUp(
        Request $request,
        AuthenticatedIdentityData $identity,
        array $stepUp,
        OidcLoginService $oidcLogin,
        LoginResponseContract $loginResponse,
    ): Response {
        $stepUpUserId = $stepUp['user_id'] ?? null;
        $startedAt = $stepUp['started_at'] ?? null;

        if ((! is_int($stepUpUserId) && ! (is_string($stepUpUserId) && $stepUpUserId !== ''))
            || ! is_int($startedAt)
            || $startedAt <= 0) {
            return PackageOidcCallbackController::backToLogin(
                new InvalidCallbackException('The SSO step-up session is invalid. Sign in again.'),
            );
        }

        $authenticationTime = $identity->authTime();
        $earliestAccepted = $startedAt - OidcStepUpController::AUTH_TIME_CLOCK_SKEW_SECONDS;

        if ($authenticationTime === null || $authenticationTime < $earliestAccepted) {
            return PackageOidcCallbackController::backToLogin(
                new InvalidCallbackException('SSO re-authentication was not recent enough. Sign in again.'),
            );
        }

        $linkedIdentity = UserIdentity::query()
            ->where('issuer', $identity->issuer)
            ->where('subject', $identity->subject)
            ->first();

        if ($linkedIdentity === null || (string) $linkedIdentity->user_id !== (string) $stepUpUserId) {
            return PackageOidcCallbackController::backToLogin(
                new InvalidCallbackException('The signed-in account does not match this SSO identity. Sign in again.'),
            );
        }

        $currentUser = $request->user();

        if ($currentUser instanceof User && (string) $currentUser->id === (string) $stepUpUserId) {
            $this->completeFreshSsoAuthentication($request, (string) $stepUpUserId);

            return redirect()->intended(Config::string('oidc.home', '/'));
        }

        if ($currentUser instanceof User) {
            Auth::guard('web')->logout();
        }

        try {
            $secondFactorChallenge = $oidcLogin->login($request, $identity);
        } catch (OidcException $exception) {
            return PackageOidcCallbackController::backToLogin($exception);
        }

        if ($secondFactorChallenge === null && $request->hasSession()) {
            $this->completeFreshSsoAuthentication($request, (string) $stepUpUserId);
        }

        return $secondFactorChallenge ?? $loginResponse->toResponse($request);
    }

    /** A fresh authentication from the linked provider can clear its step-up counter. */
    private function completeFreshSsoAuthentication(Request $request, string $userId): void
    {
        $user = $request->user('web');

        if ($user instanceof User && (string) $user->id === $userId && Config::get('access.step_up.enabled') === true) {
            // Step-up profile writes take the Access state lock before the user row.
            DB::afterCommit(
                static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::IdentityProvider),
            );
        }

        $this->stampSsoRecency($request);
    }

    private function stampSsoRecency(Request $request): void
    {
        $request->session()->put(
            RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY,
            Date::now()->unix(),
        );
    }
}
