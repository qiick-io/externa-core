<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SsoRelinkingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts provider authentication for a locally confirmed Account Settings session.
 */
final class SsoLinkController extends Controller
{
    public function start(Request $request, SsoRelinkingService $links, ProviderConfigurationRepositoryContract $provider, AuthorizationCodeFlowService $oidc): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $provider->isEnabled(), 403);
        $configuration = $provider->configuration();
        $links->startSettingsLink($request, $user, $configuration->issuer, $configuration->clientId);

        return Inertia::location($oidc->redirect($request)->getTargetUrl());
    }
}
