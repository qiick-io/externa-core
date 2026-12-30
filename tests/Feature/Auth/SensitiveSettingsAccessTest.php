<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Auth\IdentityConfirmationService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpRequirementEnum;

beforeEach(function (): void {
    $this->withoutVite();
});

it('reserves authentication configuration for instance administrators', function (): void {
    $this->seed(PermissionSeeder::class);
    $manager = User::factory()->create();
    $manager->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($manager)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->putJson(route('project.security.update'))
        ->assertForbidden();
});

it('ends an authenticated browser session for an inactive account', function (): void {
    $user = User::factory()->create(['is_active' => false]);

    $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('revokes the other database sessions and remember token after a password change', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['remember_token' => 'previous-token']);
    DB::table('sessions')->insert([
        'id' => 'another-browser',
        'user_id' => $user->id,
        'payload' => '',
        'last_activity' => now()->unix(),
    ]);

    $this->confirmSensitiveRequests();
    $this->actingAs($user)->putJson(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'harbour clouds over the bay',
        'password_confirmation' => 'harbour clouds over the bay',
    ])->assertRedirect();

    $this->assertDatabaseMissing('sessions', ['id' => 'another-browser']);
    expect($user->refresh()->remember_token)->not->toBe('previous-token');
    $this->assertAuthenticatedAs($user);
});

it('requires a fresh single-use confirmation for a password change', function (bool $hasAuthenticator): void {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->create($hasAuthenticator ? [
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['saved-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ] : []);
    // A recent page-entry confirmation does not authorise the change itself.
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id, 'auth.password_confirmed_at' => now()->unix()]);
    $destination = route('user-password.update');
    $payload = [
        'current_password' => 'password',
        'password' => 'harbour clouds over the bay',
        'password_confirmation' => 'harbour clouds over the bay',
    ];
    $challenge = $this->putJson($destination, $payload)
        ->assertStatus(423)
        ->assertJsonPath('purpose', 'user-password.update');
    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $begin = fn (string $method) => $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => $method,
    ]);

    if ($hasAuthenticator) {
        $begin('password')->assertForbidden();
        $attempt = $begin('password_and_totp')->assertOk()->json('attempt');
        $credentials = ['password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($secret)];
    } else {
        $attempt = $begin('password')->assertOk()->json('attempt');
        $credentials = ['password' => 'password'];
    }
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, ...$credentials])
        ->assertOk()->json('proof');
    $headers = ['X-Identity-Confirmation' => $proof];

    $this->putJson($destination, [...$payload, 'password' => 'other harbour clouds', 'password_confirmation' => 'other harbour clouds'], $headers)
        ->assertStatus(423);
    $this->putJson($destination, $payload, $headers)->assertRedirect();
    expect(Hash::check('harbour clouds over the bay', $user->refresh()->password))->toBeTrue();
    $this->putJson($destination, $payload, $headers)->assertStatus(423);
})->with([
    'with an authenticator' => [true],
    'without a second factor' => [false],
]);

it('lets an account that still has to enrol a factor confirm a password change', function (): void {
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'two_factor_required', true);
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $payload = [
        'current_password' => 'password',
        'password' => 'harbour clouds over the bay',
        'password_confirmation' => 'harbour clouds over the bay',
    ];
    $challenge = $this->putJson(route('user-password.update'), $payload)->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $challenge->json('context'), 'method' => 'password'])
        ->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'])
        ->assertOk()->json('proof');
    $this->postJson(route('identity-confirmation.result'), ['attempt' => $attempt])->assertSuccessful();

    $this->putJson(route('user-password.update'), $payload, ['X-Identity-Confirmation' => $proof])->assertRedirect();
    expect(Hash::check('harbour clouds over the bay', $user->refresh()->password))->toBeTrue();
});

it('asks for confirmation before processing a sensitive configuration change', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $owner->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($owner)->putJson(route('project.security.update'))
        ->assertStatus(423)
        ->assertJsonPath('code', 'identity_confirmation_required');
});

it('enforces expiry and one-time use of a browser confirmation', function (int $minutes, bool $isFresh): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $owner->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($owner)->withSession([Auth::guard('web')->getName() => $owner->id]);
    $destination = route('permissions.store');
    $payload = ['name' => 'can-review-content'];
    $challenge = $this->postJson($destination, $payload)->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');
    $headers = ['X-Identity-Confirmation' => $proof];

    $this->travel($minutes)->minutes();
    if (! $isFresh) {
        $this->postJson($destination, $payload, $headers)
            ->assertStatus(423)
            ->assertJsonPath('code', 'identity_confirmation_required');
        $this->assertDatabaseMissing('permissions', $payload);

        return;
    }

    $this->postJson($destination, ['name' => 'can-review-drafts'], $headers)->assertStatus(423);
    $this->postJson($destination, $payload, $headers)->assertRedirect(route('permissions.index'));
    $this->postJson($destination, $payload, $headers)->assertStatus(423);

    $this->assertDatabaseHas('permissions', $payload);
    $this->assertDatabaseMissing('permissions', ['name' => 'can-review-drafts']);
})->with([
    'within the confirmation window' => [4, true],
    'after the confirmation window' => [6, false],
]);

it('requires strong provider evidence even for a recent confirmation', function (array $methods, ?string $level, bool $isAllowed): void {
    $issuer = 'https://identity.example.test';
    config(['access.step_up.oidc_mfa_acr' => [$issuer => ['configured-mfa']]]);
    $action = new StepUpActionData('permissions.update', 'fingerprint', StepUpRequirementEnum::Recent);
    $identity = new StepUpIdentityData($issuer, 'member', 'nonce', now()->unix(), $level, $methods);

    expect(app(IdentityConfirmationService::class)->acceptsIdentityAssurance($action, $identity))->toBe($isAllowed);
})->with([
    'password' => [['pwd'], null, false],
    'software key or OTP' => [['swk', 'otp'], null, false],
    'multifactor' => [['mfa'], null, true],
    'hardware key' => [['hwk'], null, true],
    'configured level' => [['pwd'], 'configured-mfa', true],
]);
