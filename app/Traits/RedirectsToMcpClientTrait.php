<?php

declare(strict_types=1);

namespace App\Traits;

use App\Services\Mcp\McpOAuthServerService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Completing an authorization request answers with a redirect to the client, another origin:
 * the code on approval, an OAuth error such as `access_denied` (thrown by Passport as an
 * {@see HttpResponseException}) otherwise. The consent form is an Inertia form, so that redirect
 * must leave the Inertia visit as a full-page location change rather than an XHR redirect.
 */
trait RedirectsToMcpClientTrait
{
    /**
     * @param  Closure(): Response  $completeAuthorizationRequest
     */
    protected function redirectToClient(Request $request, Closure $completeAuthorizationRequest): Response
    {
        try {
            $clientRedirect = $completeAuthorizationRequest();
        } catch (HttpResponseException $exception) {
            $clientRedirect = $exception->getResponse();
        }

        $this->addIssuerToClientRedirect($clientRedirect);

        $location = $clientRedirect->headers->get('Location');

        if ($request->header('X-Inertia') === null || ! $clientRedirect->isRedirection() || $location === null) {
            return $clientRedirect;
        }

        return Inertia::location($location);
    }

    /**
     * RFC 9207 §2 requires one server-issued iss on success and error callbacks.
     * Keep the registered URI and its other query values encoded as Passport sent them.
     */
    protected function addIssuerToClientRedirect(Response $response): void
    {
        $location = $response->headers->get('Location');

        if (! $response->isRedirection() || $location === null) {
            return;
        }

        [$target, $fragment] = array_pad(explode('#', $location, 2), 2, null);
        [$uri, $query] = array_pad(explode('?', $target, 2), 2, '');
        $parameters = array_filter(
            explode('&', $query),
            static fn (string $part): bool => $part !== '' && urldecode(Str::before($part, '=')) !== 'iss',
        );
        $parameters[] = 'iss='.rawurlencode(app(McpOAuthServerService::class)->discoveryIssuer());

        $location = $uri.'?'.implode('&', $parameters);
        $response->headers->set('Location', $fragment === null ? $location : $location.'#'.$fragment);
    }
}
