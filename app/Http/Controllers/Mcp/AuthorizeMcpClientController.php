<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Traits\RedirectsToMcpClientTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Scope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OAuth authorization endpoint for remote MCP clients (#802): Passport's, which validates
 * the request (client, redirect URI, PKCE), sends a guest to the login page and renders the
 * consent screen ({@see McpOAuthServiceProvider} binds it to the Inertia page).
 *
 * The user is always asked. Passport would approve silently when an earlier token
 * already covers the requested scopes, but a consent here narrows (role, scopes, collections),
 * and only the consent screen can ask for that again.
 */
class AuthorizeMcpClientController extends AuthorizationController
{
    use RedirectsToMcpClientTrait;

    /**
     * Passport returns the consent page or a client response. It throws a separate authentication
     * exception for sign-in, so only its OAuth response can receive the RFC 9207 issuer.
     */
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse,
    ): Response|AuthorizationViewResponse {
        try {
            $response = parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
        } catch (OAuthServerException $exception) {
            $this->addIssuerToClientRedirect($exception->getResponse());

            throw $exception;
        }

        if ($response instanceof Response) {
            $this->addIssuerToClientRedirect($response);
        }

        return $response;
    }

    /**
     * @param  Scope[]  $scopes
     */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
