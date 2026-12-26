<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Setting;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers());
});

it('prints a fragment-only setup link and stores only its digest', function (): void {
    expect(Artisan::call('externa:setup-link'))->toBe(0);
    $matches = preg_match('/^'.preg_quote(route('setup.show'), '/').'#token=([A-Za-z0-9]{48})$/m', Artisan::output(), $link);
    expect($matches)->toBe(1);
    $token = $link[1];

    expect(Setting::query()->where('group', 'setup')->sole()->value['hash'])->toBe(hash('sha256', $token));

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup')->missing('setupToken'))
        ->assertDontSee($token);
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
    $this->postJson(route('setup.validate', ['setup_token' => $token]))->assertForbidden();
    $this->assertDatabaseCount('users', 0);
});

it('rejects unusable setup tokens at verification and submission', function (string $tokenState): void {
    $this->freezeTime();
    $setupTokens = app(SetupTokenService::class);
    $token = $setupTokens->issue();

    match ($tokenState) {
        'expired' => $this->travel(1)->hour(),
        'replaced' => $setupTokens->issue(),
        'wrong' => $token = str_repeat('z', 48),
        'missing' => $token = null,
    };

    $payload = ['setup_token' => $token];
    $this->postJson(route('setup.validate'), $payload)->assertForbidden();
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->assertDatabaseCount('users', 0);
})->with(['expired', 'replaced', 'wrong', 'missing']);

it('shares a rate limit between link checks and submissions', function (): void {
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'))->assertForbidden();
    }

    $this->postJson(route('setup.store'))->assertTooManyRequests();
});

it('uses the trusted client network for the setup rate limit', function (?string $trustedProxies, string $firstClient, string $secondClient, int $expectedStatus): void {
    config(['trustedproxy.proxies' => $trustedProxies]);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5']);
    $token = app(SetupTokenService::class)->issue();

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'), [], ['X-Forwarded-For' => $firstClient])->assertForbidden();
    }

    $this->postJson(route('setup.validate'), ['setup_token' => $token], ['X-Forwarded-For' => $secondClient])
        ->assertStatus($expectedStatus);
})->with([
    'distinct clients behind a trusted proxy' => ['10.0.0.5', '203.0.113.7', '203.0.113.8', 204],
    'clients sharing an IPv6 network' => ['10.0.0.5', '2001:db8:1:2::1', '2001:db8:1:2::2', 429],
    'forwarded addresses from an untrusted proxy' => [null, '203.0.113.7', '203.0.113.8', 429],
]);

it('locks setup for an existing account including a soft-deleted account', function (bool $isDeleted): void {
    $token = app(SetupTokenService::class)->issue();
    $organisation = Organisation::query()->findOrFail(Organisation::DEFAULT_ID);
    $user = User::factory()->create(['deleted_at' => $isDeleted ? now() : null])->refresh();
    $existingAccount = $user->getAttributes();

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup-closed'));
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertForbidden();
    $this->postJson(route('setup.store'), firstOwnerSetupPayload($token))->assertForbidden();
    $this->artisan('externa:setup-link')->assertFailed();

    expect(User::withTrashed()->sole()->getAttributes())->toBe($existingAccount)
        ->and(Organisation::query()->findOrFail(Organisation::DEFAULT_ID)->getAttributes())->toBe($organisation->getAttributes());
})->with([false, true]);

it('uses the instance password policy and keeps the token out of flashed input', function (): void {
    $token = app(SetupTokenService::class)->issue();

    $this->from(route('setup.show'))
        ->post(route('setup.store'), [...firstOwnerSetupPayload($token), 'password' => 'weak', 'password_confirmation' => 'weak'])
        ->assertRedirect(route('setup.show'))
        ->assertSessionHasErrors('password')
        ->assertSessionMissingInput('setup_token');

    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
});

it('creates and signs in the first owner and consumes the link', function (array $organisationInput, string $expectedName): void {
    config(['app.name' => 'Instance Studio']);
    $token = app(SetupTokenService::class)->issue();
    $payload = firstOwnerSetupPayload($token);
    unset($payload['organisation_name']);
    $payload = [...$payload, ...$organisationInput];

    $this->post(route('setup.store'), $payload)->assertRedirect(route('dashboard'));

    $owner = User::query()->sole();
    $this->assertAuthenticatedAs($owner);
    expect($owner->email)->toBe('owner@example.test')
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and(Hash::check($payload['password'], $owner->password))->toBeTrue()
        ->and($owner->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
    $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => $expectedName]);
    $this->assertDatabaseHas('organisation_user', ['user_id' => $owner->id, 'organisation_id' => Organisation::DEFAULT_ID]);
    $this->assertDatabaseHas('principals', ['user_id' => $owner->id, 'organisation_id' => Organisation::DEFAULT_ID, 'type' => 'user']);
    $this->assertDatabaseCount('api_keys', 0);
    expect(Setting::query()->where('group', 'setup')->sole()->value)->toBeTrue();

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup-closed'));
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->artisan('externa:setup-link')->assertFailed();
    $this->assertDatabaseCount('users', 1);
})->with([
    'custom name' => [['organisation_name' => 'First Studio'], 'First Studio'],
    'blank name' => [['organisation_name' => ''], 'Instance Studio'],
    'whitespace name' => [['organisation_name' => '   '], 'Instance Studio'],
    'omitted name' => [[], 'Instance Studio'],
]);

/** @return array{setup_token: ?string, organisation_name: string, first_name: string, last_name: string, email: string, password: string, password_confirmation: string} */
function firstOwnerSetupPayload(?string $token): array
{
    return [
        'setup_token' => $token,
        'organisation_name' => 'First Studio',
        'first_name' => 'Ada',
        'last_name' => 'Owner',
        'email' => 'OWNER@example.test',
        'password' => 'A-random-Password42!',
        'password_confirmation' => 'A-random-Password42!',
    ];
}
