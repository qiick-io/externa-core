<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
 * The callback refuses a different subject than the one linked to the current user.
 */
final class OidcStepUpController extends Controller
{
    public const string SESSION_KEY = 'oidc.step_up_user_id';

    public function __invoke(
        Request $request,
        ProviderConfigurationRepositoryContract $configurationRepository,
        AuthorizationCodeFlowService $authorizationCodeFlow,
    ): RedirectResponse {
        abort_unless($configurationRepository->isEnabled(), 404);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $request->session()->put(self::SESSION_KEY, $user->id);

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
