<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('guest 404 on web routes redirects to login', function () {
    $this->get('/this-route-does-not-exist')
        ->assertRedirect(route('login'));
});

test('authenticated 404 renders inertia page inside app layout', function () {
    $user = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'nf-dash-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);
    $user->syncRoles([$role]);

    $this->actingAs($user)
        ->get('/this-route-does-not-exist')
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 404)
            ->where('isSignedIn', true)
            ->where('homeUrl', '/dashboard'));
});

test('missing model 404 shares the app props so the page renders in the app layout', function () {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)
        ->get(route('roles.edit', ['role' => 999999]))
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('auth.user.id', $user->id));
});

test('missing collection redirects to collections list with flash error', function () {
    $user = grantCollectionPermissions(User::factory()->create());
    $collection = Collection::factory()->create();
    $collectionId = $collection->id;
    $collection->delete();

    $this->actingAs($user)
        ->get(route('collections.fields.index', ['collection' => $collectionId]))
        ->assertRedirect(route('collections.index'))
        ->assertSessionHas('error', 'This collection no longer exists.');
});

test('api 404 keeps default json response', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/this-endpoint-does-not-exist')
        ->assertNotFound()
        ->assertJsonStructure(['message']);
});

test('an unknown URL shows the 404 page to a signed-in browser session', function () {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    // The test session is always open; the cookie proves that the request itself started it,
    // without which a browser is a guest here.
    $this->actingAs($user)
        ->get('/this-route-does-not-exist')
        ->assertNotFound()
        ->assertCookie(config()->string('session.cookie'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('auth.user.id', $user->id));
});

test('signing in never returns a guest to an unknown URL', function () {
    $this->get('/this-route-does-not-exist')
        ->assertRedirect(route('login'))
        ->assertSessionMissing('url.intended');
});
