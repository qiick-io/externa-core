<?php

declare(strict_types=1);

use App\Models\User;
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
