<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('asks again for the renewed recovery codes after an earlier read confirmation', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $google2fa = new Google2FA;
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    // Two confirmations in a row: the second needs the next time step, Fortify refuses a code twice.
    $codes = [$google2fa->getCurrentOtp($secret), $google2fa->oathTotp($secret, $google2fa->getTimestamp() + 1)];

    // assertSee() checks once: after a click that navigates, wait for the page first (CI is slower).
    $waitForPath = function ($page, string $path): void {
        for ($attempt = 0; $attempt < 100 && ! str_contains((string) parse_url($page->url(), PHP_URL_PATH), $path); $attempt++) {
            usleep(100_000);
        }
        if (! str_contains((string) parse_url($page->url(), PHP_URL_PATH), $path)) {
            // Diagnostics for CI, where the screenshot is not kept: what the page and the log show.
            fwrite(STDERR, 'PAGE '.$page->url().' '.mb_substr(preg_replace('/\s+/', ' ', strip_tags($page->content())), 0, 1500).PHP_EOL);
            $log = storage_path('logs/laravel.log');
            fwrite(STDERR, 'LOG '.(is_file($log) ? mb_substr((string) file_get_contents($log), -3000) : 'none').PHP_EOL);
        }
        $page->assertPathContains($path);
    };

    $page = visit('/settings/security');
    if (str_contains($page->url(), 'confirm-password')) {
        $page->fill('password', 'password')->click('[data-test="confirm-password-button"]');
        $waitForPath($page, 'settings/security');
    }

    // Showing the existing codes needs a read confirmation; it reveals "Regenerate".
    $page->click('View recovery codes');
    $waitForPath($page, 'confirm-two-factor');
    $page->assertSee('Show the setup key, QR code or recovery codes of your authenticator app')
        ->fill('password', 'password')->fill('code', $codes[0])->click('[data-test="confirm-password-button"]');
    $waitForPath($page, 'settings/security');
    $page->click('View recovery codes')->assertSee('code-one');

    // Renewing them needs its own confirmation.
    $page->click('Regenerate codes');
    $waitForPath($page, 'confirm-two-factor');
    $page->assertSee('Renew your recovery codes')
        ->fill('password', 'password')->fill('code', $codes[1])->click('[data-test="confirm-password-button"]');
    $waitForPath($page, 'settings/security');
    $page->click('View recovery codes')->assertSee('code-one')->click('Regenerate codes');

    // The renewed set is a new read: the earlier read confirmation does not show it.
    for ($attempt = 0; $attempt < 50 && $user->fresh()->recoveryCodes() === ['code-one', 'code-two']; $attempt++) {
        usleep(100_000);
    }
    fwrite(STDERR, 'RENEWED '.json_encode($user->fresh()->recoveryCodes() !== ['code-one', 'code-two']).PHP_EOL);
    $waitForPath($page, 'confirm-two-factor');
    $page->assertSee('Show the setup key, QR code or recovery codes of your authenticator app')
        ->assertNoJavaScriptErrors();
    expect($user->fresh()->recoveryCodes())->not->toBe(['code-one', 'code-two']);
});
