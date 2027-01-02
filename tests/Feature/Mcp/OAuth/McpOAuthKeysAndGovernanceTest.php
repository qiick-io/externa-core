<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\OAuthBlockedRedirectHost;
use App\Models\Role;
use App\Models\User;
use App\Services\Mcp\McpOAuthSettingsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Tests\Support\McpOAuthTestHelpers as OAuth;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('keeps client administration reachable to managers when OAuth is disabled', function (): void {
    app(McpOAuthSettingsService::class)->persist(false);
    $manager = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanManageApiKeys->value]);

    $this->actingAs($manager)->get(route('mcp-oauth-clients.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/mcp-oauth-clients/index')
            ->where('isMcpOAuthEnabled', false));

    $this->actingAs(User::factory()->create())
        ->get(route('mcp-oauth-clients.index'))
        ->assertForbidden();
});

it('answers 503 with a clear error when OAuth is on but Passport keys are missing', function (): void {
    config([
        'ai.mcp.enabled' => true,
        'passport.private_key' => null,
        'passport.public_key' => null,
    ]);

    // Avoid leftover key files from other tests in this process.
    foreach (['oauth-private.key', 'oauth-public.key'] as $fileName) {
        $path = storage_path($fileName);
        if (is_file($path)) {
            unlink($path);
        }
    }

    $this->getJson('/health/ready')->assertOk()->assertJsonPath('checks.passport_keys', 'missing');

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertStatus(503)
        ->assertJsonPath('error', 'temporarily_unavailable');

    $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => [OAuth::REDIRECT_URI],
    ])->assertStatus(503)->assertJsonPath('error', 'temporarily_unavailable');
});

it('reports passport_keys on the ready probe only while OAuth is configured on', function (): void {
    OAuth::enableOAuth();

    $this->getJson('/health/ready')->assertOk()->assertJsonPath('checks.passport_keys', 'ok');

    app(McpOAuthSettingsService::class)->persist(false);

    expect($this->getJson('/health/ready')->json('checks'))->not->toHaveKey('passport_keys');
});

it('lists clients for an admin and blocks a client so its tokens are refused', function (): void {
    OAuth::enableOAuth();

    $role = Role::query()->create([
        'name' => 'mcp-oauth-admin-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->syncPermissions([
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanManageApiKeys->value,
        ...allCollectionPermissions(),
    ]);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->syncRoles([$role]);

    $issued = OAuth::issueAccessToken($this, $admin, ['scopes' => ['collections:read'], 'role_id' => $role->id]);

    $this->actingAs($admin)
        ->get('/settings/mcp-oauth-clients')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/mcp-oauth-clients/index')
            ->has('clients.data', 1)
            ->where('clients.data.0.id', $issued['client_id']));

    // The authorized client is the oldest, so it sits alone on page two and keeps its grant state.
    DB::table('oauth_clients')->where('id', $issued['client_id'])->update(['created_at' => now()->subYear()]);
    Client::factory()->asPublic()->count(10)->create(['redirect_uris' => ['https://unused.example/callback']]);
    $this->actingAs($admin)
        ->get('/settings/mcp-oauth-clients?per_page=10&clients_page=2')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('clients.total', 11)
            ->has('clients.data', 1)
            ->where('clients.data.0.id', $issued['client_id'])
            ->where('clients.data.0.has_authorization', true));

    $this->actingAs($admin)
        ->post('/settings/mcp-oauth-clients/'.$issued['client_id'].'/block')
        ->assertRedirect();

    expect(Client::query()->findOrFail($issued['client_id'])->revoked)->toBeTrue()
        ->and($issued['grant']->fresh()->isRevoked())->toBeTrue();

    OAuth::mcpRequest($this, $issued['access_token'])->assertUnauthorized();
});

it('lets an admin block and unblock a redirect host', function (): void {
    OAuth::enableOAuth();

    $role = Role::query()->create([
        'name' => 'mcp-oauth-host-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->givePermissionTo(PermissionEnum::CanManageApiKeys->value);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->syncRoles([$role]);

    $this->actingAs($admin)
        ->post('/settings/mcp-oauth-clients/blocked-hosts', ['host' => 'Evil.Example'])
        ->assertRedirect();

    expect(OAuthBlockedRedirectHost::query()->where('host', 'evil.example')->exists())->toBeTrue();

    $blockedHost = OAuthBlockedRedirectHost::query()->where('host', 'evil.example')->sole();

    $this->actingAs($admin)
        ->delete('/settings/mcp-oauth-clients/blocked-hosts/'.$blockedHost->id)
        ->assertRedirect();

    expect(OAuthBlockedRedirectHost::query()->count())->toBe(0);
});

it('prunes unused OAuth clients older than the retention window', function (): void {
    OAuth::enableOAuth();

    $owner = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'mcp-oauth-prune-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $unused = Client::factory()->asPublic()->create([
        'name' => 'Unused',
        'redirect_uris' => [OAuth::REDIRECT_URI],
        'created_at' => now()->subHours(25),
    ]);
    $kept = Client::factory()->asPublic()->create([
        'name' => 'Kept',
        'redirect_uris' => [OAuth::REDIRECT_URI],
        'created_at' => now()->subHours(25),
    ]);
    $recentUnused = Client::factory()->asPublic()->create([
        'name' => 'Recent unused',
        'redirect_uris' => [OAuth::REDIRECT_URI],
        'created_at' => now()->subHours(2),
    ]);
    ApiKey::query()->create([
        'name' => 'grant',
        'key_prefix' => 'oauth_kept',
        'key_hash' => ApiKey::hashSecret('secret'),
        'oauth_client_id' => $kept->getKey(),
        'owner_id' => $owner->id,
        'created_by' => $owner->id,
        'role_id' => $role->id,
        'scopes' => ['collections:read'],
    ]);

    $this->artisan('externa:prune-unused-oauth-clients')->assertSuccessful();

    expect(Client::query()->whereKey($unused->getKey())->exists())->toBeFalse()
        ->and(Client::query()->whereKey($kept->getKey())->exists())->toBeTrue()
        ->and(Client::query()->whereKey($recentUnused->getKey())->exists())->toBeTrue();
});

it('keeps a client that is authorised while the prune runs', function (): void {
    OAuth::enableOAuth();

    $owner = User::factory()->create();
    $role = Role::query()->create(['name' => 'mcp-oauth-race-'.uniqid(), 'guard_name' => 'web', 'is_system' => false, 'is_assignable' => true]);
    $client = Client::factory()->asPublic()->create([
        'name' => 'Authorised during the run',
        'redirect_uris' => [OAuth::REDIRECT_URI],
        'created_at' => now()->subHours(25),
    ]);
    $isGranted = false;

    // The grant lands after the command selected the client and before it deletes it.
    DB::listen(function (QueryExecuted $query) use ($client, $owner, $role, &$isGranted): void {
        if ($isGranted || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'oauth_clients') || ! str_contains($query->sql, 'limit')) {
            return;
        }

        $isGranted = true;
        ApiKey::query()->create([
            'name' => 'grant',
            'key_prefix' => 'oauth_race',
            'key_hash' => ApiKey::hashSecret('secret'),
            'oauth_client_id' => $client->getKey(),
            'owner_id' => $owner->id,
            'created_by' => $owner->id,
            'role_id' => $role->id,
            'scopes' => ['collections:read'],
        ]);
    });

    $this->artisan('externa:prune-unused-oauth-clients')->expectsOutputToContain('Deleted 0 unused OAuth client(s).')->assertSuccessful();

    expect($isGranted)->toBeTrue()
        ->and(Client::query()->whereKey($client->getKey())->exists())->toBeTrue();
});

it('finds unused OAuth clients with an anti-join, never NOT IN', function (): void {
    OAuth::enableOAuth();
    Client::factory()->asPublic()->create(['name' => 'Unused', 'redirect_uris' => [OAuth::REDIRECT_URI], 'created_at' => now()->subHours(25)]);
    DB::enableQueryLog();

    $this->artisan('externa:prune-unused-oauth-clients')->assertSuccessful();

    $clientQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'oauth_clients'));

    expect($clientQueries->filter(fn (string $sql): bool => str_contains($sql, 'not exists')))->not->toBeEmpty()
        ->and($clientQueries->filter(fn (string $sql): bool => str_contains(strtolower($sql), 'not in')))->toBeEmpty();
});
