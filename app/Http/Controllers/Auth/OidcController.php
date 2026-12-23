<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\OidcSocialiteFactoryService;
use App\Services\Auth\OidcUserResolverService;
use App\Services\Auth\SsoRelinkingService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * OIDC authorize redirect + callback into the Fortify web session.
 */
class OidcController extends Controller
{
    public function redirect(OidcSocialiteFactoryService $factory): RedirectResponse
    {
        abort_unless($factory->isEnabled(), 404);

        return $factory->driver()->redirect();
    }

    public function callback(
        Request $request,
        OidcSocialiteFactoryService $factory,
        OidcUserResolverService $resolver,
        SsoRelinkingService $links,
        ProjectSecuritySettingsService $provider,
        LoginResponseContract $loginResponse,
    ): Response {
        abort_unless($factory->isEnabled(), 404);

        try {
            $socialiteUser = $factory->driver()->user();
            $actor = $request->user();
            if ($actor instanceof User) {
                $linked = $links->completeSettingsLink(
                    $request,
                    $actor,
                    rtrim((string) $provider->oidcIssuer(), '/'),
                    (string) $provider->oidcClientId(),
                    trim((string) $socialiteUser->getId()),
                    $resolver->hasVerifiedProviderEmail($socialiteUser) ? $socialiteUser->getEmail() : null,
                );

                return $linked === false
                    ? to_route('security.edit')->withErrors(['email' => __('The SSO link request expired or is no longer available.')])
                    : to_route('security.edit');
            }

            $user = $resolver->resolve($socialiteUser);
        } catch (ValidationException $e) {
            // IdP is the Referer; back() would bounce Keycloak↔callback forever.
            throw $e->redirectTo(route('login'));
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'email' => __('SSO login failed. Try again or use email and password.'),
            ])->redirectTo(route('login'));
        }

        Auth::login($user, remember: true);

        return $loginResponse->toResponse($request);
    }
}
