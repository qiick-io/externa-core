<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\OidcSettingsRepositoryService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Tests\TestCase;

const OIDC_RC13_ISSUER = 'https://idp.example.com/realms/test';

const OIDC_RC13_CLIENT_ID = 'externa-app';

const OIDC_RC13_CLIENT_SECRET = 'fake-client-secret';

beforeEach(function (): void {
    if (config('app.key') === null || config('app.key') === '') {
        Config::set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    }

    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function enableOidcForRc13Smoke(array $overrides = []): void
{
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', array_merge([
        'oidc_enabled' => true,
        'oidc_issuer' => OIDC_RC13_ISSUER,
        'oidc_client_id' => OIDC_RC13_CLIENT_ID,
        'oidc_client_secret' => Crypt::encryptString(OIDC_RC13_CLIENT_SECRET),
        'oidc_button_label' => 'Company SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $claims
 */
function signInThroughSsoForRc13Smoke(TestCase $testCase, FakeIdentityProvider $identityProvider, array $claims = []): void
{
    $authorizationUrl = (string) $testCase->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');

    $testCase->get($identityProvider->authorize($authorizationUrl, $claims))->assertRedirect();
}

test('oidc settings expose the provider client secret only through clientSecret after laravel-oidc rc13', function (): void {
    enableOidcForRc13Smoke();

    expect(app(ProviderConfigurationRepositoryContract::class))->toBeInstanceOf(OidcSettingsRepositoryService::class);

    $configuration = app(ProviderConfigurationRepositoryContract::class)->configuration();

    expect($configuration->clientSecret())->toBe(OIDC_RC13_CLIENT_SECRET)
        ->and(json_encode($configuration))->not->toContain(OIDC_RC13_CLIENT_SECRET)
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});

test('sso sign-in and rp-initiated logout still work after laravel-oidc rc13', function (): void {
    $identityProvider = FakeIdentityProvider::fake(OIDC_RC13_ISSUER, OIDC_RC13_CLIENT_ID, OIDC_RC13_CLIENT_SECRET);
    enableOidcForRc13Smoke();
    $user = User::factory()->create();
    UserIdentity::query()->create(['user_id' => $user->getKey(), 'issuer' => OIDC_RC13_ISSUER, 'subject' => 'externa-rc13-sub']);

    signInThroughSsoForRc13Smoke($this, $identityProvider, ['sub' => 'externa-rc13-sub']);

    $this->assertAuthenticatedAs($user);

    $this->post(route('logout'))->assertRedirect();

    $this->assertGuest();
});
