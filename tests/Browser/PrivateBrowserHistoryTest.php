<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Pest\Browser\Api\AwaitableWebpage;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(RoleEnum::SuperAdmin->value);
    $this->privateUser = User::factory()->create();
});

/** Open a page whose props contain a different person's email under a real browser session. */
function visitPrivateUserList(User $admin, User $privateUser): AwaitableWebpage
{
    $page = visit('/users')
        ->fill('email', $admin->email)
        ->fill('password', 'password')
        ->click('@login-button')
        ->waitForText($privateUser->email)
        ->assertPathIs('/users');

    return $page->assertScript('history.state?.page instanceof ArrayBuffer');
}

it('prevents Back from restoring private page props after logout', function (): void {
    $page = visitPrivateUserList($this->admin, $this->privateUser);
    $previousHistoryKey = $page->script("sessionStorage.getItem('historyKey')");
    expect($previousHistoryKey)->toBeString()->not->toBeEmpty();

    $page->click('@sidebar-menu-button')
        ->click('@logout-button')
        ->waitForText('Log in to your account')
        ->assertPathIs('/login');
    expect($page->script("sessionStorage.getItem('historyKey')"))->not->toBe($previousHistoryKey);

    $page->back()
        ->waitForText('Log in to your account')
        ->assertPathIs('/login')
        ->assertDontSee($this->privateUser->email)
        ->assertNoJavaScriptErrors();
});

it('revalidates private Back navigation before a remotely revoked browser restores props', function (): void {
    $page = visitPrivateUserList($this->admin, $this->privateUser);

    $page->click('a[data-sidebar="menu-button"][href$="/settings/profile"]')
        ->waitForText('Update your name, username, email, language and timezone')
        ->assertPathIs('/settings/profile');

    $this->admin->forceFill(['is_active' => false])->save();
    // Pest's in-process server shares the guard between requests in this test.
    Auth::forgetGuards();

    $page->back()
        ->waitForText('Log in to your account')
        ->assertPathIs('/login')
        ->assertDontSee($this->privateUser->email)
        ->assertNoJavaScriptErrors();
});
