<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Models\User;
use App\Services\Auth\LegacyOidcSubjectBridgeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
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
 * to the same user id stored in the session. Success stamps {@see RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY}
 * (never Fortify's `auth.password_confirmed_at`) and returns to the intended page.
 */
final class OidcCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        ProviderConfigurationRepositoryContract $configurationRepository,
        AuthorizationCodeFlowService $authorizationCodeFlow,
        LegacyOidcSubjectBridgeService $legacySubjectBridge,
        OidcLoginService $oidcLogin,
        LoginResponseContract $loginResponse,
    ): Response {
        abort_unless($configurationRepository->isEnabled(), 404);

        $stepUpUserId = $request->session()->pull(OidcStepUpController::SESSION_KEY);

        try {
            $identity = $authorizationCodeFlow->handleCallback($request);
            $legacySubjectBridge->promoteIfNeeded($identity);

            if (is_int($stepUpUserId) || (is_string($stepUpUserId) && $stepUpUserId !== '')) {
                return $this->completeStepUp($request, $identity, $stepUpUserId, $oidcLogin, $loginResponse);
            }

            $secondFactorChallenge = $oidcLogin->login($request, $identity);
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
     * Step-up: the IdP subject must already be linked to the user who started the round trip.
     */
    private function completeStepUp(
        Request $request,
        AuthenticatedIdentityData $identity,
        int|string $stepUpUserId,
        OidcLoginService $oidcLogin,
        LoginResponseContract $loginResponse,
    ): Response {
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
            $this->stampSsoRecency($request);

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
            $this->stampSsoRecency($request);
        }

        return $secondFactorChallenge ?? $loginResponse->toResponse($request);
    }

    private function stampSsoRecency(Request $request): void
    {
        $request->session()->put(
            RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY,
            Date::now()->unix(),
        );
    }
}
