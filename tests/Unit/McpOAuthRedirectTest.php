<?php

declare(strict_types=1);

use App\Traits\RedirectsToMcpClientTrait;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;

it('puts the issuer in the callback query and preserves the fragment', function (string $callback, string $expected): void {
    config(['mcp.authorization_server' => 'https://issuer.example/externa']);
    $controller = new class
    {
        use RedirectsToMcpClientTrait {
            redirectToClient as public;
        }
    };

    $response = $controller->redirectToClient(
        Request::create('/oauth/authorize'),
        fn (): RedirectResponse => new RedirectResponse($callback),
    );

    expect($response->headers->get('Location'))->toBe($expected);
})->with([
    'callback with a query' => [
        'https://client.example/callback?code=example&state=state-value#return%2fto',
        'https://client.example/callback?code=example&state=state-value&iss=https%3A%2F%2Fissuer.example%2Fexterna#return%2fto',
    ],
    'question mark in the fragment' => [
        'https://client.example/callback#return?tab=oauth',
        'https://client.example/callback?iss=https%3A%2F%2Fissuer.example%2Fexterna#return?tab=oauth',
    ],
]);
