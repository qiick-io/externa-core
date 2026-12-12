<?php

declare(strict_types=1);

use App\Console\Commands\PurgeMcpOAuthTokensCommand;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\Support\McpOAuthTestHelpers as OAuth;

/**
 * Token history `passport:purge` keeps (rotated refresh tokens and their access tokens, until the
 * refresh token expires; RFC 9700 §4.14.2): revocation must still work on a family of any size,
 * and the purge must keep the lineage while League still accepts the refresh token.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    OAuth::enableOAuth();

    $this->role = Role::query()->create([
        'name' => 'mcp-oauth-history-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $this->role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);

    $this->user = User::factory()->create(['is_active' => true]);
    $this->user->syncRoles([$this->role]);
});

/** More rows than SQLite's 32,766 bound parameters (PostgreSQL allows 65,535). */
const RETAINED_ROTATIONS = 33_000;

/** Revoked access tokens of earlier rotations of `$grant`, as the purge now keeps them. */
function seedRetainedRotations(User $user, ApiKey $grant, int $count, bool $isRevoked = true): void
{
    $now = now();

    foreach (array_chunk(range(1, $count), 500) as $chunk) {
        DB::table('oauth_access_tokens')->insert(array_map(static fn (int $index): array => [
            'id' => hash('sha256', $grant->id.'-'.$index).str_repeat('0', 16),
            'user_id' => $user->id,
            'client_id' => $grant->oauth_client_id,
            'api_key_id' => $grant->id,
            'audience' => OAuth::resource(),
            'scopes' => '["mcp:use"]',
            'revoked' => $isRevoked,
            'created_at' => $now,
            'updated_at' => $now,
            'expires_at' => $now->copy()->subDay(),
        ], $chunk));
    }
}

function refreshWith(object $test, string $clientId, string $refreshToken): TestResponse
{
    return $test->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => $clientId,
        'resource' => OAuth::resource(),
    ]);
}

it('revokes a client whose retained history is larger than the driver\'s parameter limit', function (string $path): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    $current = $issued['access_token'];

    if ($path === 'replay') {
        $current = refreshWith($this, $issued['client_id'], $issued['refresh_token'])->assertOk()->json('access_token');
    }

    seedRetainedRotations($this->user, $issued['grant'], RETAINED_ROTATIONS, isRevoked: false);
    OAuth::mcpRequest($this, $current)->assertOk();

    match ($path) {
        'disconnect' => $this->actingAs($this->user)->delete('/settings/connected-apps/'.$issued['grant']->id)->assertRedirect(),
        'block' => $this->actingAs(grantAiPermissions(User::factory()->create(['is_active' => true]), [PermissionEnum::CanManageApiKeys->value]))
            ->post('/settings/mcp-oauth-clients/'.$issued['client_id'].'/block')
            ->assertRedirect(),
        'replay' => refreshWith($this, $issued['client_id'], $issued['refresh_token'])->assertStatus(400),
    };
    auth()->forgetGuards();

    expect($issued['grant']->fresh()->isRevoked())->toBeTrue()
        ->and(Token::query()->where('client_id', $issued['client_id'])->where('revoked', false)->count())->toBe(0)
        ->and(RefreshToken::query()->where('revoked', false)->count())->toBe(0);
    OAuth::mcpRequest($this, $current)->assertUnauthorized();
})->with([
    'the user disconnects the app' => 'disconnect',
    'an administrator blocks the client' => 'block',
    'a rotated refresh token is replayed' => 'replay',
]);

it('keeps the lineage through the refresh token\'s expiry second and the overlap margin', function (): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    /** @var RefreshToken $rotated */
    $rotated = RefreshToken::query()->sole();
    $this->travel(1)->days();
    refreshWith($this, $issued['client_id'], $issued['refresh_token'])->assertOk();

    // League refuses only when expire_time < time(): this second still reaches the repository.
    foreach ([0, PurgeMcpOAuthTokensCommand::LINEAGE_GRACE_SECONDS] as $secondsAfterExpiry) {
        $this->travelTo($rotated->expires_at->addSeconds($secondsAfterExpiry));
        $this->artisan('passport:purge')->assertSuccessful();

        expect(RefreshToken::query()->whereKey($rotated->id)->exists())->toBeTrue()
            ->and(Token::query()->whereKey($rotated->access_token_id)->exists())->toBeTrue();
    }

    $this->travel(1)->seconds();
    $this->artisan('passport:purge')->assertSuccessful();

    expect(RefreshToken::query()->whereKey($rotated->id)->exists())->toBeFalse()
        ->and(Token::query()->whereKey($rotated->access_token_id)->exists())->toBeFalse()
        ->and(RefreshToken::query()->count())->toBe(1);
});

it('purges in chunks, previews with --dry-run and runs daily on one server', function (): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    $purgeable = PurgeMcpOAuthTokensCommand::CHUNK_SIZE * 2 + 1;
    seedRetainedRotations($this->user, $issued['grant'], $purgeable);

    $this->artisan('passport:purge', ['--dry-run' => true])
        ->expectsOutputToContain("Would purge {$purgeable} access tokens")
        ->assertSuccessful();
    expect(Token::query()->count())->toBe($purgeable + 1);

    $this->artisan('passport:purge')->expectsOutputToContain("Purged {$purgeable} access tokens")->assertSuccessful();
    expect(Token::query()->count())->toBe(1);

    $event = collect(app(Schedule::class)->events())
        ->first(static fn ($event): bool => str_contains((string) $event->command, 'passport:purge'));

    expect($event?->expression)->toBe('0 0 * * *')
        ->and($event?->onOneServer)->toBeTrue()
        ->and($event?->withoutOverlapping)->toBeTrue();
});
