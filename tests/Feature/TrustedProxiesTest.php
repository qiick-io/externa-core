<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RuntimeException;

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

it('refuses boot when TRUSTED_PROXIES holds a catch-all entry', function (string $trustedProxies): void {
    expect(fn () => bootApplicationWithTrustedProxies($trustedProxies))
        ->toThrow(RuntimeException::class, 'TRUSTED_PROXIES must list the reverse proxy addresses');
})->with([
    '*',
    ' * ',
    '**',
    '10.0.0.1, *',
    '0.0.0.0/0',
    '10.0.0.0/0',
    '0.0.0.0/00',
    '0.0.0.0/1, 128.0.0.0/1',
    '::/0',
    '0::0/0',
    '::/1, 8000::/1',
    '192.168.1.1, ::/0',
]);

it('refuses catch-all proxy trust via the deployment command', function (string $proxies): void {
    config(['trustedproxy.proxies' => $proxies]);

    $this->artisan('externa:check-trusted-proxies')
        ->expectsOutputToContain('TRUSTED_PROXIES must list the reverse proxy addresses')
        ->assertFailed();
})->with([
    '*',
    '**',
    '0.0.0.0/0',
    '10.0.0.0/0',
    '0.0.0.0/00',
    '0.0.0.0/1, 128.0.0.0/1',
    '::/0',
    '0::0/0',
    '::/1, 8000::/1',
    '192.168.1.1, ::/0',
]);

it('keeps the proxy check quiet for supported configurations', function (?string $proxies): void {
    config(['trustedproxy.proxies' => $proxies]);

    $this->artisan('externa:check-trusted-proxies')->doesntExpectOutput()->assertSuccessful();
})->with([
    'production with explicit proxies' => '192.168.1.1, 10.0.0.0/24, fd00::/64',
    'direct connections' => null,
    'private IPv4 ranges' => '10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16',
    'shared IPv4 range' => '100.64.0.0/10',
    'private IPv6 ranges' => 'fc00::/7, fd00::/8',
    'single bridge gateway' => '172.18.0.1',
]);

/**
 * Boots a fresh application with TRUSTED_PROXIES set before providers run.
 */
function bootApplicationWithTrustedProxies(string $trustedProxies): void
{
    $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $trustedProxies;
    putenv('TRUSTED_PROXIES='.$trustedProxies);

    try {
        $testCase = test()->createApplication();
        unset($testCase);
    } finally {
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
        putenv('TRUSTED_PROXIES');
    }
}