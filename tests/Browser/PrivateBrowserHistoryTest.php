<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Responses\LogoutResponse;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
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

it('discards the app history key before the provider logout handoff', function (): void {
    // The local stand-in reports the state after the real logout page follows the provider redirect.
    Route::get('/test-provider-logout', static fn () => response('Provider signed out'));
    Event::listen(Logout::class, static function (): void {
        request()->attributes->set(LogoutResponse::END_SESSION_ATTRIBUTE, url('/test-provider-logout'));
    });

    $page = visitPrivateUserList($this->admin, $this->privateUser);
    $previousHistoryKey = $page->script("sessionStorage.getItem('historyKey')");
    expect($previousHistoryKey)->toBeString()->not->toBeEmpty();

    $page->click('@sidebar-menu-button')
        ->click('@logout-button')
        ->waitForText('Provider signed out')
        ->assertPathIs('/test-provider-logout');

    expect($page->script("sessionStorage.getItem('historyKey')"))->not->toBe($previousHistoryKey);
    $page->back()
        ->waitForText('Log in to your account')
        ->assertDontSee($this->privateUser->email)
        ->assertNoJavaScriptErrors();
});

it('confirms signing out other browsers before deleting their sessions', function (): void {
    config(['session.driver' => 'database']);
    // The in-process server may have resolved the guard with the previous session driver.
    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    DB::table('sessions')->insert([
        'id' => 'another-browser',
        'user_id' => $this->admin->id,
        'ip_address' => '203.0.113.10',
        'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/120.0.0.0',
        'payload' => '',
        'last_activity' => now()->unix(),
    ]);

    $page = visit('/login')
        ->fill('email', $this->admin->email)
        ->fill('password', 'password')
        ->click('@login-button')
        ->waitForText('Latest activity')
        ->assertPathIs('/dashboard');
    $page->navigate('/settings/sessions')
        ->waitForText('Confirm your password')
        ->fill('password', 'password')
        ->click('@confirm-password-button')
        ->waitForText('Sign out of all other browsers')
        ->assertPathIs('/settings/sessions');

    $page->click('@sign-out-other-sessions')->click('@confirm-destructive');
    $this->assertDatabaseHas('sessions', ['id' => 'another-browser']);
    $page->assertMissing('@confirm-destructive')->waitForText('Current password');
    confirmBrowserIdentity($page->page());
    $page->waitForText('Signed out of all other browsers.')->assertPathIs('/settings/sessions');
    $this->assertDatabaseMissing('sessions', ['id' => 'another-browser']);
});
