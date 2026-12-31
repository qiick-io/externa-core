<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\LegacyApiKeyReviewService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Fortify\Features;
use Spatie\Activitylog\Models\Activity;

/*
 * Account recovery revokes the person's own API keys. Keys from before 1.5.0 that 1.4 may have
 * given to a person while they belonged to a shared integration wait for the operator's review.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->user = User::factory()->create();
    $this->personalKey = ApiKey::factory()->create(['owner_id' => $this->user->id]);
    $this->legacyKey = ApiKey::factory()->create(['owner_id' => $this->user->id, 'key_prefix' => 'ek_abcdefghi']);
    DB::table('api_keys')->where('id', $this->legacyKey->id)->update(['legacy_review_key_hash' => DB::raw('key_hash')]);
    $this->otherKey = ApiKey::factory()->create(['owner_id' => User::factory()->create()->id]);
    $this->ownerlessKey = ApiKey::factory()->create(['owner_id' => null]);
});

function expectRecoveredKeys(object $test, bool $isLegacyKeyRevoked = false): void
{
    expect($test->personalKey->fresh()->isRevoked())->toBeTrue()
        ->and($test->legacyKey->fresh()->isRevoked())->toBe($isLegacyKeyRevoked)
        ->and($test->otherKey->fresh()->isRevoked())->toBeFalse()
        ->and($test->ownerlessKey->fresh()->isRevoked())->toBeFalse()
        ->and(Activity::query()->where('event', 'account_recovered')->where('subject_id', $test->user->id)->exists())->toBeTrue();
}

it('revokes personal keys and defers legacy keys when an operator resets the factors', function (): void {
    Log::spy();
    config(['activitylog.enabled' => false]);

    $this->artisan('externa:reset-factors', [
        'email' => $this->user->email, '--reason' => 'Video call', '--operator' => 'Ticket 1', '--force' => true,
    ])->assertSuccessful();

    expectRecoveredKeys($this);
    expect(Activity::query()->where('event', 'api_key_revoked')->where('subject_id', $this->personalKey->id)->exists())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'legacy API keys'))->once();
});

it('revokes personal keys on an emailed password reset', function (): void {
    Notification::fake();
    $this->post(route('password.email'), ['email' => $this->user->email]);

    Notification::assertSentTo($this->user, ResetPassword::class, function (ResetPassword $notification): bool {
        $this->post(route('password.update'), [
            'token' => $notification->token, 'email' => $this->user->email,
            'password' => 'a-brand-new-long-password-1', 'password_confirmation' => 'a-brand-new-long-password-1',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expectRecoveredKeys($this);
});

it('revokes personal keys when an administrator sets the password, also through the assistant', function (string $channel): void {
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    if ($channel === 'users page') {
        $this->put(route('users.update', $this->user), [
            'first_name' => $this->user->first_name, 'email' => $this->user->email, 'password' => 'a-brand-new-long-password-2',
        ])->assertSessionHasNoErrors();
    } else {
        config(['ai.tools.destructive_enabled' => true]);
        $answer = (string) (new ManageUsers)->handle(new ToolRequest([
            'action' => 'update', 'user_id' => $this->user->id, 'password' => 'a-brand-new-long-password-3',
        ]));
        expect($answer)->toContain('"ok": true');
    }

    expectRecoveredKeys($this);
})->with(['users page', 'assistant']);

it('keeps keys when an administrator edits a user without a password', function (): void {
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($admin)->put(route('users.update', $this->user), [
        'first_name' => 'Renamed', 'email' => $this->user->email, 'password' => '',
    ])->assertSessionHasNoErrors();

    expect($this->personalKey->fresh()->isRevoked())->toBeFalse();
});

it('revokes personal keys on a recovery-code sign-in', function (): void {
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $this->user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post(route('login'), ['email' => $this->user->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'code-one'])->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($this->user);
    expect($this->user->fresh()->recoveryCodes())->not->toContain('code-one');
    expectRecoveredKeys($this);
});

it('revokes a legacy key once its secret was rotated or the review is complete', function (bool $isRotated): void {
    if ($isRotated) {
        $this->legacyKey->forceFill(['key_hash' => hash('sha256', 'rotated')])->save();
    } else {
        $this->artisan('externa:review-legacy-api-keys', ['--confirm' => true, '--operator' => 'Ops, ticket 2'])->assertSuccessful();
        expect(app(LegacyApiKeyReviewService::class)->isComplete())->toBeTrue();
    }

    $this->artisan('externa:reset-factors', [
        'email' => $this->user->email, '--reason' => 'Video call', '--operator' => 'Ticket 1', '--force' => true,
    ])->assertSuccessful();

    expectRecoveredKeys($this, isLegacyKeyRevoked: true);
})->with(['rotated' => true, 'review complete' => false]);

it('lists legacy keys and refuses shared keys or a missing operator on 1.5.x', function (): void {
    $this->artisan('externa:review-legacy-api-keys', ['--dry-run' => true])
        ->expectsOutputToContain($this->legacyKey->uuid)
        ->assertSuccessful();
    $this->artisan('externa:review-legacy-api-keys', ['--confirm' => true, '--operator' => 'Ops', '--shared' => [$this->legacyKey->uuid]])
        ->expectsOutputToContain('Externa 1.6.0 converts shared keys')
        ->assertFailed();
    $this->artisan('externa:review-legacy-api-keys', ['--confirm' => true])->assertFailed();

    expect(app(LegacyApiKeyReviewService::class)->isComplete())->toBeFalse()
        ->and($this->legacyKey->fresh()->isLegacyReviewCandidate())->toBeTrue();
});

it('records the legacy keys that exist at upgrade', function (): void {
    $legacy = ApiKey::factory()->create(['owner_id' => $this->user->id, 'key_prefix' => 'ek_zyxwvutsr']);
    $revoked = ApiKey::factory()->revoked()->create(['owner_id' => $this->user->id, 'key_prefix' => 'ek_revokedaa']);
    $migration = require database_path('migrations/2026_12_30_230000_snapshot_legacy_api_keys_for_recovery.php');

    $migration->up();

    expect($legacy->fresh()->isLegacyReviewCandidate())->toBeTrue()
        ->and($revoked->fresh()->legacy_review_key_hash)->toBeNull()
        ->and($this->personalKey->fresh()->legacy_review_key_hash)->toBeNull()
        ->and($this->ownerlessKey->fresh()->legacy_review_key_hash)->toBeNull();
});
