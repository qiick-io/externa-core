<?php

declare(strict_types=1);

namespace App\Mcp\Adapters;

use App\Services\Mcp\McpOAuthRedirectUriService;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestEvent;
use Psr\Http\Message\ServerRequestInterface;

/** Allows native clients to select an HTTP loopback port while League binds the original URI to the code. */
final class McpOAuthAuthCodeGrant extends AuthCodeGrant
{
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        if (! McpOAuthRedirectUriService::hasRegisteredRedirectUri((array) $client->getRedirectUri(), $redirectUri)) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));

            throw OAuthServerException::invalidClient($request);
        }
    }
}
