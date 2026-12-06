<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Http\Controllers\OidcCallbackController as PackageOidcCallbackController;
use Qiick\Oidc\Http\Controllers\OidcRedirectController;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;

/**
 * Authenticated SSO step-up for Account → Sessions / Security.
 *
 * Unlike {@see OidcRedirectController} (guest-only login),
 * this route sits behind `auth` so a signed-in SSO-only user can complete a fresh IdP
 * round trip (`prompt=login`, `max_age=0`) without being bounced home by the guest middleware.
 * The callback refuses a different subject than the one linked to the current user, and
 * requires a fresh ID-token `auth_time` at or after the stored step-up start (OIDC Core §3.1.2.1).
 */
final class OidcStepUpController extends Controller
{
    /**
     * Session payload: `['user_id' => int|string, 'started_at' => int]` (Unix seconds).
     */
    public const string SESSION_KEY = 'oidc.step_up_user_id';

    /**
     * Allowed IdP clock skew when comparing `auth_time` to the step-up start.
     */
    public const int AUTH_TIME_CLOCK_SKEW_SECONDS = 120;

    public function __invoke(
        Request $request,
        ProviderConfigurationRepositoryContract $configurationRepository,
        AuthorizationCodeFlowService $authorizationCodeFlow,
    ): RedirectResponse {
        abort_unless($configurationRepository->isEnabled(), 404);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $request->session()->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'started_at' => Date::now()->unix(),
        ]);

        try {
            return $authorizationCodeFlow->redirect($request, [
                'prompt' => 'login',
                'max_age' => '0',
            ]);
        } catch (OidcException $exception) {
            $request->session()->forget(self::SESSION_KEY);

            return PackageOidcCallbackController::backToLogin($exception);
        }
    }
}
