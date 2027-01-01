<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\VerifyChangedEmailNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

it('verifies a guest mailbox only after the visitor confirms the emailed link', function (bool $isDark): void {
    $user = User::factory()->unverified()->create();
    $browser = visit('/login');
    $page = ($isDark ? $browser->inDarkMode() : $browser->inLightMode())->assertPathIs('/login');

    URL::useOrigin(Str::beforeLast($page->url(), '/login'));
    $notice = new VerifyChangedEmailNotification($user->id, $user->email_change_version);
    $link = $notice->toMail(new AnonymousNotifiable)->actionUrl;
    URL::useOrigin(null);

    $page->navigate($link)->waitForText('Confirm email address');
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();

    $page->click('Confirm email address')
        ->waitForText('Your email address has been verified.')
        ->assertPathIs('/login')
        ->assertNoJavaScriptErrors();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
})->with(['light mode' => [false], 'dark mode' => [true]]);
