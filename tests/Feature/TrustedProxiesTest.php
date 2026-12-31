<?php

use App\Enums\RoleEnum;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Security\TrustedProxiesCheckService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Route::get('/__trusted-proxy-probe', fn () => response()->json([
        'ip' => request()->ip(),
        'secure' => request()->isSecure(),
    ]));
});

it('reads TRUSTED_PROXIES from the environment', function (): void {
    $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = '10.0.0.0/8';

    try {
        expect((require config_path('trustedproxy.php'))['proxies'])->toBe('10.0.0.0/8');
    } finally {
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    }
});

$forwarded = ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'];

it('ignores forwarded headers when no proxy is trusted', function () use ($forwarded): void {
    config(['trustedproxy.proxies' => null]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->getJson('/__trusted-proxy-probe', $forwarded)
        ->assertJson(['ip' => '10.0.0.5', 'secure' => false]);
});

it('uses the forwarded client ip behind a trusted proxy', function (?string $proxies) use ($forwarded): void {
    config(['trustedproxy.proxies' => $proxies]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->getJson('/__trusted-proxy-probe', $forwarded)
        ->assertJson(['ip' => '203.0.113.7', 'secure' => true]);
})->with(['wildcard' => '*', 'cidr list' => '192.168.1.1, 10.0.0.0/8']);

it('warns about catch-all proxy trust in production without blocking deployment', function (string $proxies): void {
    app()->instance('env', 'production');
    config(['trustedproxy.proxies' => $proxies]);

    $this->artisan('externa:check-trusted-proxies')
        ->expectsOutputToContain('Catch-all TRUSTED_PROXIES')
        ->assertSuccessful();
})->with([
    '*',
    '**',
    '0.0.0.0/0',
    '10.0.0.0/0',
    '0.0.0.0/1, 128.0.0.0/1',
    '::/0',
    '0::0/0',
    '192.168.1.1, ::/0',
]);

it('keeps the proxy check quiet for supported configurations', function (string $environment, ?string $proxies): void {
    app()->instance('env', $environment);
    config(['trustedproxy.proxies' => $proxies]);

    $this->artisan('externa:check-trusted-proxies')->doesntExpectOutput()->assertSuccessful();
})->with([
    'production with explicit proxies' => ['production', '192.168.1.1, 10.0.0.0/24, fd00::/64'],
    'direct connections in production' => ['production', null],
    'private IPv4 ranges' => ['production', '10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16'],
    'private IPv6 ranges' => ['production', 'fc00::/7, fd00::/8'],
    'local testing with wildcard proxies' => ['local', '*'],
]);

it('logs the catch-all warning once per interval when the app boots in production', function (): void {
    app()->instance('env', 'production');
    config(['trustedproxy.proxies' => '*']);
    Log::spy();

    $provider = new AppServiceProvider(app());
    (fn () => $this->warnAboutCatchAllTrustedProxies())->call($provider);
    (fn () => $this->warnAboutCatchAllTrustedProxies())->call($provider);

    Log::shouldHaveReceived('warning')->with(TrustedProxiesCheckService::WARNING)->once();
});

it('shows the catch-all warning on the security settings page', function (string $environment, bool $isWarned): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    app()->instance('env', $environment);
    config(['trustedproxy.proxies' => '*']);

    $this->actingAs($admin)->get(route('project.security.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('isTrustedProxiesCatchAll', $isWarned));
})->with(['production' => ['production', true], 'local' => ['local', false]]);
