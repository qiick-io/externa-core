<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnedApiKeysAction;
use App\Actions\Auth\ConfirmSsoEmailOwnershipAction;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\LegacyApiKeyReviewService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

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
    $review = app(LegacyApiKeyReviewService::class);
    $recover = app(ConfirmSsoEmailOwnershipAction::class);
    app(ImportOwnedApiKeysAction::class)->execute();

    $this->artisan('externa:review-legacy-api-keys', [
        '--dry-run' => true, '--confirm' => true, '--shared' => [$shared->uuid], '--operator' => 'Integration inventory',
    ])->expectsOutputToContain('Recorded owner ID')->assertSuccessful();
    expect($review->isComplete())->toBeFalse()
        ->and($shared->fresh()->owner_id)->toBe($owner->id);

    $recover->execute($owner, Hash::make('recovery-before-review'));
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
    $this->assertDatabaseMissing('activity_log', ['event' => 'api_key_service_owner_confirmed', 'subject_id' => $shared->id]);
    $shouldRejectAudit = false;

    $before = $shared->fresh();
    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$shared->uuid], '--operator' => 'Integration inventory',
    ])->assertSuccessful();

    expect($review->isComplete())->toBeTrue();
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

    $recover->execute($owner, Hash::make('recovery-after-review'));
    expect($shared->fresh()->revoked_at)->toBeNull()
        ->and($personal->fresh()->revoked_at)->not->toBeNull();
    app(ApiKeyAuthenticatorService::class)->assertCredentialActive($shared->fresh());
    Notification::assertSentOnDemandTimes(AccountRecoveredNotification::class, 2);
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

    $this->artisan('externa:review-legacy-api-keys', [
        '--confirm' => true, '--shared' => [$key->uuid], '--operator' => 'Integration inventory',
    ])->expectsOutputToContain('Move its integration to OAuth')->assertFailed();
    expect(app(LegacyApiKeyReviewService::class)->isComplete())->toBeFalse()
        ->and($key->fresh()->owner_id)->toBe($owner->id);
});
