<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\FactorConfirmation;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use Laravel\Passport\Client;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\StepUp\StepUpService;

/*
 * Removing a passkey or adding another factor needs a strong confirmation: a passkey or the password plus a code.
 */

beforeEach(function (): void {
    $this->skipUnlessFortifyFeature(Features::passkeys());
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->passkey = $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => bin2hex(random_bytes(16)),
        'credential' => ['publicKeyCredentialId' => 'cred-manage', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    $this->actingAs($this->user)->withSession([
        Auth::guard('web')->getName() => $this->user->id,
        'auth.password_confirmed_at' => now()->unix(),
    ]);
    $this->confirm = function (TestResponse $challenge, string $method, array $credentials): string {
        $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $begin = $this->postJson(route('access.step-up.begin'), ['context' => $challenge->json('context'), 'method' => $method]);
        if (! $begin->isOk()) {
            return '';
        }

        return (string) $this->postJson(route('access.step-up.verify'), ['attempt' => $begin->json('attempt'), ...$credentials])->json('proof');
    };
    $this->strongProof = fn (TestResponse $challenge): string => ($this->confirm)($challenge, 'password_and_totp', [
        'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret),
    ]);
});

it('removes a passkey only after a strong confirmation', function (): void {
    $client = Client::factory()->asPublic()->create();
    $grant = ApiKey::factory()->create(['owner_id' => $this->user->id, 'oauth_client_id' => $client->getKey()]);
    $personalKey = ApiKey::factory()->create(['owner_id' => $this->user->id]);
    $otherGrant = ApiKey::factory()->create(['owner_id' => User::factory()->create()->id, 'oauth_client_id' => $client->getKey()]);
    $tokenId = (string) Str::uuid();
    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId, 'user_id' => $this->user->id, 'client_id' => $client->getKey(), 'api_key_id' => $grant->id, 'revoked' => false,
    ]);

    $challenge = $this->deleteJson(route('passkey.destroy', $this->passkey))
        ->assertStatus(423)
        ->assertJsonPath('purpose', 'passkey.destroy');
    expect(($this->confirm)($challenge, 'password', ['password' => 'password']))->toBe('')
        ->and(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeTrue()
        ->and($grant->fresh()->isRevoked())->toBeFalse();

    $proof = ($this->strongProof)($challenge);
    $this->deleteJson(route('passkey.destroy', $this->passkey), [], ['X-Identity-Confirmation' => $proof])->assertSuccessful();

    expect(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeFalse()
        ->and($grant->fresh()->isRevoked())->toBeTrue()
        ->and($grant->fresh()->revoked_by)->toBe($this->user->id)
        ->and($personalKey->fresh()->isRevoked())->toBeFalse()
        ->and($otherGrant->fresh()->isRevoked())->toBeFalse();
    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $tokenId, 'revoked' => true]);
    $this->assertDatabaseHas('activity_log', ['event' => 'api_key_revoked', 'subject_id' => $grant->id, 'causer_id' => $this->user->id]);
});

it('adds another passkey only within one strong confirmation', function (): void {
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
    $challenge = $this->getJson(route('passkey.registration-options'))->assertStatus(423);

    $proof = ($this->strongProof)($challenge);
    $this->getJson(route('passkey.registration-options'), ['X-Identity-Confirmation' => $proof])->assertOk();
    $confirmedSession = app('session.store')->all();

    // The confirmation covers the ceremony it started: new options need a new one, and one registration attempt.
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);

    // A copy of the confirmed session cannot spend the same ceremony again.
    app('session.store')->replace($confirmedSession);
    app('session.store')->save();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
});

it('keeps registering a first passkey possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id, 'auth.password_confirmed_at' => now()->unix()]);

    $this->getJson(route('passkey.registration-options'))->assertOk();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
});

it('keeps the passkey ceremony in its own table, so no cache can revive or lose it', function (): void {
    $proof = ($this->strongProof)($this->getJson(route('passkey.registration-options'))->assertStatus(423));
    $this->getJson(route('passkey.registration-options'), ['X-Identity-Confirmation' => $proof])->assertOk();
    $confirmedSession = app('session.store')->all();
    $flushCaches = function (): void {
        Cache::store('array')->flush();
        Cache::store('database')->flush();
    };

    // Cache maintenance, and a deployment without the database cache store, change nothing.
    $flushCaches();
    config(['cache.stores.database' => null]);
    app('cache')->forgetDriver('database');
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();

    app('session.store')->replace($confirmedSession);
    app('session.store')->save();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
});

it('prunes expired factor confirmations in batches, on one server, with a dry run', function (): void {
    FactorConfirmation::issue($this->user, 'passkey.store', 'factors', null, StepUpService::FRESHNESS);
    FactorConfirmation::issue($this->user, 'passkey.store', 'factors', null, StepUpService::FRESHNESS);
    $this->travel(StepUpService::FRESHNESS + 1)->seconds();
    FactorConfirmation::issue($this->user, 'passkey.store', 'factors', null, StepUpService::FRESHNESS);
    expect(FactorConfirmation::query()->count())->toBe(3);

    $this->artisan('model:prune', ['--model' => [FactorConfirmation::class], '--pretend' => true])->assertSuccessful();
    expect(FactorConfirmation::query()->count())->toBe(3);
    $this->artisan('model:prune', ['--model' => [FactorConfirmation::class], '--chunk' => 1])->assertSuccessful();

    // The live confirmation stays.
    expect(FactorConfirmation::query()->count())->toBe(1);
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune')
        && str_contains((string) $event->command, 'FactorConfirmation'));
    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('spends the receipt it accepts, even when the receipt expires during the request', function (): void {
    $proof = ($this->strongProof)($this->getJson(route('passkey.registration-options'))->assertStatus(423));
    $this->getJson(route('passkey.registration-options'), ['X-Identity-Confirmation' => $proof])->assertOk();
    $isExpired = false;
    DB::listen(function (QueryExecuted $query) use (&$isExpired): void {
        if (! $isExpired && str_contains($query->sql, 'factor_confirmations')) {
            $isExpired = true;
            DB::table('factor_confirmations')->update(['expires_at' => now()->subSecond()]);
        }
    });

    $status = $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->getStatusCode();

    // Either the request was refused, or it went through on a receipt it spent.
    expect($status !== 422 || FactorConfirmation::query()->whereNotNull('consumed_at')->exists())->toBeTrue();
});
