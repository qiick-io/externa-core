<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SsoLinkGrantService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Presents the explicit approval for an SSO identity and resumes the normal provider sign-in.
 */
final class SsoLinkController extends Controller
{
    public function start(Request $request, SsoLinkGrantService $links, ProviderConfigurationRepositoryContract $provider, AuthorizationCodeFlowService $oidc): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $provider->isEnabled(), 403);
        $configuration = $provider->configuration();
        $links->startSettingsLink($request, $user, $configuration->issuer);

        return $oidc->redirect($request);
    }

    public function show(Request $request, SsoLinkGrantService $links): InertiaResponse|RedirectResponse
    {
        $pending = $links->pending($request);

        return $pending === null ? to_route($request->user() === null ? 'login' : 'security.edit') : Inertia::render('auth/confirm-sso-link', [
            'email' => $pending->email,
            'confirmation' => $pending->id,
            'confirmationUrl' => route('sso-link.confirm'),
            'cancelUrl' => route($pending->isSettingsLink ? 'security.edit' : 'login'),
        ]);
    }

    public function confirm(Request $request, SsoLinkGrantService $links, ProviderConfigurationRepositoryContract $provider): Response
    {
        abort_unless($provider->isEnabled(), 403);
        $configuration = $provider->configuration();
        $pending = $links->confirm($request, $configuration->issuer, $configuration->clientId);
        if ($pending === null) {
            return to_route($request->user() === null ? 'login' : 'security.edit')->withErrors([
                'email' => __('The SSO link request expired or is no longer available.'),
            ]);
        }

        // Start a fresh exchange for ordinary sign-in so no provider tokens are stored in the pending approval.
        return $pending->isSettingsLink ? to_route('security.edit') : Inertia::location(route('oidc.redirect'));
    }
}
