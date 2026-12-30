<?php

declare(strict_types=1);

use App\Models\User;
use Tests\Support\McpOAuthTestHelpers;

it('opens client registration only once the first owner exists', function (): void {
    McpOAuthTestHelpers::enableOAuth();
    $register = fn () => $this->postJson('/oauth/register', [
        'client_name' => 'Unknown client',
        'redirect_uris' => [McpOAuthTestHelpers::REDIRECT_URI],
    ]);

    $register()->assertNotFound();
    $this->assertDatabaseCount('oauth_clients', 0);

    User::factory()->create();
    $register()->assertCreated();
});
