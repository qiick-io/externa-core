<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Validation\Rules\Password;

it('reveals the first-owner form only for a valid fragment and completes setup', function (string $scheme): void {
    config(['app.name' => 'Instance Studio']);
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers());

    $path = route('setup.show', absolute: false);
    $pending = visit($path);
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->assertSee('php artisan externa:setup-link')
        ->assertMissing('#organisation_name');

    $page->script('window.location.hash = "token=invalid"');
    $page->assertSee('This setup link is invalid or has expired.')
        ->assertMissing('#organisation_name');

    $token = app(SetupTokenService::class)->issue();
    // Pest's test server rewrites visit URLs without fragments. Paste the link into the same tab.
    $page->script('window.location.hash = '.json_encode('token='.$token, JSON_THROW_ON_ERROR));
    $page->assertSee('Organisation name (optional)')
        ->assertFragmentIs('')
        ->assertValue('organisation_name', 'Instance Studio')
        ->fill('organisation_name', 'First Studio')
        ->type('first_name', 'Ada')
        ->type('email', 'ada@example.test')
        ->type('password', 'A-random-Password42!')
        ->type('password_confirmation', 'A-random-Password42!')
        ->press('Create organisation and owner')
        ->waitForText('Dashboard')
        ->assertPathIs(route('dashboard', absolute: false))
        ->assertNoJavaScriptErrors();

    expect(User::query()->sole()->email)->toBe('ada@example.test')
        ->and(Organisation::query()->sole()->name)->toBe('First Studio');
})->with(['light', 'dark']);
