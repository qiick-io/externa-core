<?php

declare(strict_types=1);

use App\Actions\RevokeBrowserSessionAction;
use App\Actions\RevokeOtherBrowserSessionsAction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('encrypts authenticated Inertia pages and keeps them out of HTTP caches', function (): void {
    config(['inertia.history.encrypt' => false]);

    $response = $this->actingAs(User::factory()->create())->get(route('profile.edit'));

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->inertiaPage())->toHaveKey('encryptHistory', true);
});

it('clears history for the affected browser after a remote session invalidation', function (array $changes): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $user->forceFill($changes)->save();

    $this->get(route('profile.edit'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('inertia.clear_history', true);
    $this->assertGuest();

    $response = $this->get(route('login'));

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->inertiaPage())->toHaveKey('clearHistory', true);
})->with([
    'administrator deactivation' => [['is_active' => false]],
    'session revocation' => [['browser_session_version' => Str::uuid()->toString()]],
]);

it('clears history at the guest landing page when the session is already gone', function (): void {
    $response = $this->get(route('login'));

    expect($response->inertiaPage())->toHaveKey('clearHistory', true);
});

it('clears history after revalidating a revoked browser even when its remember cookie still signs in', function (bool $isBulkRevocation): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $login = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => true])->assertRedirect();
    $sessionCookie = $login->getCookie(config()->string('session.cookie'), false);
    $rememberCookie = $login->getCookie(Auth::guard('web')->getRecallerName(), false);
    $sessionId = DB::table('sessions')->where('user_id', $user->id)->soleValue('id');

    if ($isBulkRevocation) {
        app(RevokeOtherBrowserSessionsAction::class)->execute($user, 'retained-browser');
    } else {
        app(RevokeBrowserSessionAction::class)->execute($user, $sessionId);
    }
    $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);

    Auth::forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $response = $this
        ->withUnencryptedCookie($sessionCookie->getName(), $sessionCookie->getValue())
        ->withUnencryptedCookie($rememberCookie->getName(), $rememberCookie->getValue())
        ->get(route('profile.edit'));

    if ($isBulkRevocation) {
        $response->assertRedirect(route('login'));
        $this->assertGuest();
        $response = $this->get(route('login'));
    } else {
        $this->assertAuthenticatedAs($user);
        expect(Auth::guard('web')->viaRemember())->toBeTrue();
    }

    $response->assertOk();
    expect($response->inertiaPage())->toHaveKey('clearHistory', true);
})->with(['individual' => [false], 'bulk' => [true]]);

it('clears browser history when identity confirmation terminates the session', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $challenge = $this->getJson(route('profile.export'))->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    for ($failureNumber = 1; $failureNumber <= 5; $failureNumber++) {
        $attempt = $this->postJson(route('access.step-up.begin'), [
            'context' => $challenge->json('context'),
            'method' => 'password',
        ])->assertOk()->json('attempt');
        $response = $this->postJson(route('access.step-up.verify'), [
            'attempt' => $attempt,
            'password' => 'incorrect',
        ])->assertStatus($failureNumber < 5 ? 422 : 401);
        $cookie = $response->getCookie(config()->string('session.cookie'), false);
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    $this->assertGuest();
    expect(session('inertia.clear_history'))->toBeTrue()
        ->and($this->get(route('login'))->inertiaPage())->toHaveKey('clearHistory', true);
});
