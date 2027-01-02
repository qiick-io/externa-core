<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('authenticated 403 renders the unified error page', function (): void {
    $user = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'err-403-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);
    $user->syncRoles([$role]);

    Route::middleware(['web', 'auth'])->get('/__test/forbidden', function (): never {
        abort(403);
    });

    $this->actingAs($user)
        ->get('/__test/forbidden')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 403)
            ->where('isSignedIn', true));
});

test('authenticated 503 renders the unified error page', function (): void {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    Route::middleware(['web', 'auth'])->get('/__test/unavailable', function (): never {
        abort(503);
    });

    $this->actingAs($user)
        ->get('/__test/unavailable')
        ->assertStatus(503)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 503));
});

test('shared props of one request never reach the next request in the same process', function (string $firstUrl, int $firstStatus): void {
    // Without a session the error page shares nothing, so it shows whatever the previous request left behind.
    Route::get('/__test/without-session', static fn () => abort(503));
    Route::middleware('web')->get('/__test/forbidden-page', static fn () => abort(403));
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)->get($firstUrl)->assertStatus($firstStatus)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.email', $user->email)->etc());

    expect(Inertia::getShared())->toBe([]);

    $this->get('/__test/without-session')->assertStatus(503)
        ->assertDontSee($user->email)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->missing('auth')->missing('flash'));
})->with([
    'after an error page' => ['/__test/forbidden-page', 403],
    'after a normal page' => ['/dashboard', 200],
]);

test('an Inertia request gets the error page for every error status, never the raw modal', function (): void {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    Route::middleware(['web', 'auth'])->get('/__test/throttled', fn () => abort(429, headers: ['Retry-After' => '30']));
    Route::middleware(['web', 'auth'])->get('/__test/broken-shared-props', function (): never {
        // A shared prop that fails while the page renders, as when the database is down.
        Inertia::share('broken', fn () => throw new RuntimeException('database down'));
        abort(403);
    });
    $inertia = [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];

    $this->actingAs($user)->get('/__test/throttled', $inertia)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '30')
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.status', 503);

    $this->actingAs($user)->get('/__test/broken-shared-props', $inertia)
        ->assertForbidden()
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.isSignedIn', false)
        ->assertJsonMissingPath('props.broken');
});
