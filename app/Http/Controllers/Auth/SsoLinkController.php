<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\OidcSocialiteFactoryService;
use App\Services\Auth\SsoRelinkingService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts provider authentication for a locally confirmed Account Settings session.
 */
final class SsoLinkController extends Controller
{
    public function start(Request $request, SsoRelinkingService $links, ProjectSecuritySettingsService $provider, OidcSocialiteFactoryService $oidc): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $provider->isOidcLoginAvailable(), 403);
        $links->startSettingsLink($request, $user, rtrim((string) $provider->oidcIssuer(), '/'), (string) $provider->oidcClientId());

        return Inertia::location($oidc->driver()->redirect()->getTargetUrl());
    }
}
