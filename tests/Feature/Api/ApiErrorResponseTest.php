<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/*
 * API clients get machine-readable errors and rate limits, whether or not they send an Accept header.
 */

beforeEach(fn () => $this->seed([PermissionSeeder::class, RoleSeeder::class]));

it('answers API errors as JSON without an Accept header', function (): void {
    $posts = makePostsCollection();
    $assertJson = fn (string $method, string $url, int $status, array $server = []) => $this->call($method, $url, [], [], [], $server)
        ->assertStatus($status)->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['message']);

    $assertJson('GET', '/api/v1/nope', 404);
    $assertJson('GET', '/api/v1/collections/nope', 404);
    $assertJson('GET', "/api/v1/collections/{$posts->slug}/items", 403);
    $assertJson('GET', '/api/v1/collections', 401, ['HTTP_AUTHORIZATION' => 'Bearer invalid']);
    grantPublicActions($posts, [CollectionPermissionActionEnum::Create]);
    $assertJson('POST', "/api/v1/collections/{$posts->slug}/items/batch", 422);
});

it('keeps the web error responses', function (): void {
    $this->get('/nope')->assertRedirect(route('login'));
});

it('reports the API key limit on every response and says when to retry', function (): void {
    $auth = makeApiKeyForRole();
    $auth['key']->forceFill(['rate_limit_per_minute' => 2])->save();
    $request = fn () => $this->withToken($auth['plain'])->get('/api/v1/collections');

    $request()->assertOk()->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', '1');
    $request()->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

    $refused = $request()->assertStatus(429)->assertHeader('Content-Type', 'application/json')
        ->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', '0');
    expect((int) $refused->headers->get('Retry-After'))->toBeBetween(1, 60);
});

it('reports the limit that runs out first', function (int $costLimit, string $limit, string $remaining): void {
    config(['api.cost_limit' => $costLimit, 'api.cost.base' => 1]);
    $auth = makeApiKeyForRole();
    $auth['key']->forceFill(['rate_limit_per_minute' => 10])->save();

    $this->withToken($auth['plain'])->getJson('/api/v1/collections')->assertOk()
        ->assertHeader('X-RateLimit-Limit', $limit)->assertHeader('X-RateLimit-Remaining', $remaining);
})->with(['cost budget' => [5, '5', '4'], 'key limit' => [50, '10', '9']]);
