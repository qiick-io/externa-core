<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnedApiKeysAction;
use App\Actions\ApiKeys\RotateApiKeyAction;
use App\Actions\Auth\ConfirmSsoEmailOwnershipAction;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\LegacyApiKeyReviewService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Passport\Client;

/** Backfill the already migrated column without committing RefreshDatabase's transaction on MySQL. */
function snapshotLegacyApiKeysForReview(): void
{
    $migration = require database_path('migrations/2026_12_30_230000_snapshot_legacy_api_keys_for_recovery.php');
    $migration->up();
}

it('keeps ambiguous keys before review and preserves only selected shared keys through later recovery', function (): void {
    Notification::fake();
    Log::spy();
    $owner = User::factory()->create();
    $shared = ApiKey::factory()->create([
        'key_prefix' => 'ek_shared000',
        'owner_id' => $owner->id,
        'organisation_id' => Organisation::DEFAULT_ID,
    ]);
    $personal = ApiKey::factory()->create([
        'key_prefix' => 'ek_personal0',
        'owner_id' => $owner->id,
        'created_by' => $owner->id,
        'organisation_id' => Organisation::DEFAULT_ID,
    ]);
    $recent = ApiKey::factory()->create(['owner_id' => $owner->id, 'organisation_id' => Organisation::DEFAULT_ID]);
    snapshotLegacyApiKeysForReview();
    $review = app(LegacyApiKeyReviewService::class);
    $recover = app(ConfirmSsoEmailOwnershipAction::class);
    app(ImportOwnedApiKeysAction::class)->execute();

    $this->artisan('externa:review-legacy-api-keys', [
        '--dry-run' => true, '--confirm' => true, '--shared' => [$shared->uuid], '--operator' => 'Integration inventory',
    ])->expectsOutputToContain('Recorded owner ID')->assertSuccessful();
    expect($review->isComplete())->toBeFalse()
        ->and($shared->fresh()->owner_id)->toBe($owner->id);

    expect($recover->execute($owner, Hash::make('recovery-before-review'), resetToken: Password::broker()->createToken($owner)))->toBeTrue();
    expect($shared->fresh()->revoked_at)->toBeNull()
        ->and($personal->fresh()->revoked_at)->toBeNull()
        ->and($recent->fresh()->revoked_at)->not->toBeNull();
    Log::shouldHaveReceived('warning')->with('Account recovery kept legacy API keys pending the ownership review.', [
        'user_public_id' => $owner->public_id, 'pending_legacy_keys' => 2,
    ])->once();

    $shouldRejectAudit = true;
    Activity::creating(static function (Activity $activity) use (&$shouldRejectAudit): ?bool {
        return $shouldRejectAudit && $activity->event === 'api_key_ownership_review_completed' ? false : null;
    });
    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$shared->uuid], '--operator' => 'Integration inventory',
    ])->assertFailed();
    expect($review->isComplete())->toBeFalse()->and($shared->fresh()->owner_id)->toBe($owner->id);
    expect($personal->fresh()->isLegacyReviewCandidate())->toBeTrue();
    $this->assertDatabaseMissing('activity_log', ['event' => 'api_key_service_owner_confirmed', 'subject_id' => $shared->id]);
    $shouldRejectAudit = false;

    $before = $shared->fresh();
    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$shared->uuid], '--operator' => 'Integration inventory',
    ])->assertSuccessful();

    expect($review->isComplete())->toBeTrue();
    expect($personal->fresh()->isLegacyReviewCandidate())->toBeFalse()
        ->and($personal->fresh()->revoked_at)->toBeNull();
    $shared->refresh();
    expect($shared->owner_id)->toBeNull()
        ->and($shared->ownerPrincipal->type)->toBe('service')
        ->and($shared->ownerPrincipal->owner->user_id)->toBe($owner->id)
        ->and($shared->ceilingPrincipal->owner_principal_id)->toBe($shared->ownerPrincipal->owner_principal_id)
        ->and($shared->key_hash)->toBe($before->key_hash)
        ->and($shared->scopes)->toBe($before->scopes)
        ->and($shared->ceiling_version)->toBe($before->ceiling_version + 1);
    $this->assertDatabaseHas('activity_log', ['event' => 'api_key_service_owner_confirmed', 'subject_id' => $shared->id]);
    $this->assertDatabaseHas('activity_log', ['event' => 'api_key_ownership_review_completed']);
    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$personal->uuid], '--operator' => 'Integration inventory',
    ])->expectsOutputToContain('ownership review is complete')->assertFailed();
    expect($personal->fresh()->owner_id)->toBe($owner->id);

    expect($recover->execute($owner, Hash::make('recovery-after-review'), resetToken: Password::broker()->createToken($owner)))->toBeTrue();
    expect($shared->fresh()->revoked_at)->toBeNull()
        ->and($personal->fresh()->revoked_at)->not->toBeNull();
    app(ApiKeyAuthenticatorService::class)->assertCredentialActive($shared->fresh());
    Notification::assertSentOnDemandTimes(AccountRecoveredNotification::class, 2);
    $notices = Notification::sent(new AnonymousNotifiable, AccountRecoveredNotification::class);
    $firstNotice = $notices->first();
    $lastNotice = $notices->last();
    $pendingNotice = 'Recovery left some legacy API keys active because their ownership had not been reviewed.';
    expect($firstNotice->toMail(new stdClass)->introLines)->toContain($pendingNotice)
        ->and($lastNotice->toMail(new stdClass)->introLines)->not->toContain($pendingNotice);
});

it('keeps the review pending if an operator selects a key that can only authenticate to MCP', function (): void {
    $owner = User::factory()->create();
    $key = ApiKey::factory()->create([
        'key_prefix' => 'ek_mcponly00',
        'owner_id' => $owner->id,
        'organisation_id' => Organisation::DEFAULT_ID,
        'scopes' => ['mcp:read'],
        'is_legacy_mcp_only' => true,
    ]);
    snapshotLegacyApiKeysForReview();

    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$key->uuid], '--operator' => 'Integration inventory',
    ])->expectsOutputToContain('Move its integration to OAuth')->assertFailed();
    expect(app(LegacyApiKeyReviewService::class)->isComplete())->toBeFalse()
        ->and($key->fresh()->owner_id)->toBe($owner->id);
});

it('freezes only the active human legacy key rows already present at upgrade', function (): void {
    $owner = User::factory()->create();
    $client = Client::factory()->asPublic()->create();
    $legacy = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_legacy000']);
    $ownerless = ApiKey::factory()->create(['key_prefix' => 'ek_ownerless']);
    $modern = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ekXother0000']);
    $oauthGrant = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_grant0000', 'oauth_client_id' => $client->getKey()]);
    $expired = ApiKey::factory()->expired()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_expired00']);
    $revoked = ApiKey::factory()->revoked()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_revoked00']);

    snapshotLegacyApiKeysForReview();
    $new = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_new000000']);

    expect($legacy->fresh()->isLegacyReviewCandidate())->toBeTrue();
    foreach ([$ownerless, $modern, $oauthGrant, $expired, $revoked, $new] as $key) {
        expect($key->fresh()->legacy_review_key_hash)->toBeNull();
    }

    expect($legacy->fresh()->toArray())->not->toHaveKey('legacy_review_key_hash');
});

it('revokes a rotated legacy key before review even though its prefix is unchanged', function (bool $isPriorVersionWriter): void {
    Notification::fake();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $key = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_rotate000']);
    snapshotLegacyApiKeysForReview();
    expect($key->fresh()->isLegacyReviewCandidate())->toBeTrue();

    if ($isPriorVersionWriter) {
        DB::table('api_keys')->where('id', $key->id)->update([
            'previous_key_hash' => $key->key_hash,
            'key_hash' => hash('sha256', Str::random(43)),
        ]);
    } else {
        app(RotateApiKeyAction::class)->execute($key, $owner);
        expect($key->fresh()->legacy_review_key_hash)->toBeNull();
    }

    expect($key->fresh()->key_prefix)->toBe($key->key_prefix)
        ->and($key->fresh()->isLegacyReviewCandidate())->toBeFalse();
    expect(app(ConfirmSsoEmailOwnershipAction::class)->execute($owner, Hash::make('recovery-after-rotation'), resetToken: Password::broker()->createToken($owner)))->toBeTrue();
    expect($key->fresh()->revoked_at)->not->toBeNull();
    Notification::assertSentOnDemand(AccountRecoveredNotification::class, fn ($notice): bool => ! $notice->hasPendingLegacyKeys);
})->with(['current rotation path' => false, 'a previous-version process' => true]);

it('rejects unconfirmed operator identity and UUIDs outside the upgrade cohort', function (string $selection): void {
    $owner = User::factory()->create();
    $candidate = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_legacy000']);
    $modern = ApiKey::factory()->create(['owner_id' => $owner->id]);
    snapshotLegacyApiKeysForReview();
    $newLegacy = ApiKey::factory()->create(['owner_id' => $owner->id, 'key_prefix' => 'ek_new000000']);
    $operator = $selection === 'missing operator' ? null : 'Integration inventory';
    $uuid = match ($selection) {
        'missing operator' => $candidate->uuid,
        'modern key' => $modern->uuid,
        'new legacy row' => $newLegacy->uuid,
        'unknown UUID' => (string) Str::uuid(),
    };

    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$uuid], '--operator' => $operator,
    ])->assertFailed();
    expect(app(LegacyApiKeyReviewService::class)->isComplete())->toBeFalse()
        ->and($candidate->fresh()->isLegacyReviewCandidate())->toBeTrue()
        ->and($candidate->fresh()->owner_id)->toBe($owner->id);
})->with(['missing operator', 'modern key', 'new legacy row', 'unknown UUID']);
