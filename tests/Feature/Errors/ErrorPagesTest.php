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

/** The headers Inertia's client sends, with the current asset version so a GET is not sent to reload. */
function errorPageInertiaHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];
}

test('an error page never carries or uses up session flash such as a new API key', function (): void {
    config(['app.debug' => false]);
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    Route::middleware(['web', 'auth'])->post('/__test/issue-key', function () {
        Inertia::flash(['plain_text_api_key' => 'ext_private_key_value']);

        return redirect('/__test/keys');
    });
    Route::middleware(['web', 'auth'])->get('/__test/keys', fn () => abort(403));
    Route::middleware(['web', 'auth'])->get('/__test/broken-keys', function (): never {
        Inertia::share('broken', fn () => throw new RuntimeException('database down'));
        abort(503);
    });
    Route::middleware(['web', 'auth'])->get('/__test/keys-recovered', fn () => Inertia::render('errors/error-page', ['status' => 404]));
    Route::middleware(['web', 'auth'])->post('/__test/invalid-form', fn () => back()->withErrors(['name' => 'Enter a name.']));
    $headers = errorPageInertiaHeaders();
    $this->actingAs($user);

    $this->post('/__test/issue-key', [], $headers)->assertRedirect('/__test/keys');
    foreach (['/__test/keys', '/__test/broken-keys'] as $url) {
        $this->get($url, $headers)
            ->assertJsonPath('component', 'errors/error-page')
            ->assertJsonMissingPath('flash.plain_text_api_key')
            ->assertDontSee('ext_private_key_value');
    }
    // Shown once, on the page it was meant for.
    $this->get('/__test/keys-recovered', $headers)->assertJsonPath('flash.plain_text_api_key', 'ext_private_key_value');
    $this->get('/__test/keys-recovered', $headers)->assertJsonMissingPath('flash.plain_text_api_key');

    // Validation errors reach the error page once and are not renewed by it.
    $this->from('/__test/keys')->post('/__test/invalid-form', [], $headers)->assertRedirect('/__test/keys');
    $this->get('/__test/keys', $headers)->assertForbidden()->assertJsonPath('props.errors.name', 'Enter a name.');
    $this->get('/__test/keys-recovered', $headers)->assertJsonPath('props.errors', fn (mixed $errors): bool => empty($errors));
});

test('an expired session goes back on this site, and a guest goes straight to sign-in', function (string $referer, ?string $intended): void {
    Route::middleware('web')->post('/__test/expired', fn () => abort(419));
    $referer = str_replace('{app}', rtrim(url('/'), '/'), $referer);
    $intended = $intended === null ? null : str_replace('{app}', rtrim(url('/'), '/'), $intended);

    $this->post('/__test/expired', [], [...errorPageInertiaHeaders(), 'Referer' => $referer])
        ->assertStatus(303)
        ->assertRedirect(route('login'));
    expect(session('url.intended'))->toBe($intended);
    $this->get(route('login'), errorPageInertiaHeaders())->assertJsonPath('flash.error', 'Your session expired. Please try again.');
})->with([
    'foreign referer' => ['https://attacker.example/phish', null],
    'other port' => ['{app}:8080/dashboard', null],
    'protected page' => ['{app}/dashboard', '{app}/dashboard'],
]);

test('a signed-in expired session goes back to the same-origin page', function (): void {
    Route::middleware('web')->post('/__test/expired', fn () => abort(419));
    $dashboard = url('/dashboard');

    $this->actingAs(User::factory()->create())
        ->post('/__test/expired', [], [...errorPageInertiaHeaders(), 'Referer' => $dashboard])
        ->assertStatus(303)
        ->assertRedirect($dashboard);
});

test('a failed Inertia change keeps its status and offers the retry only to a page visit', function (): void {
    config(['app.debug' => false]);
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    Route::middleware(['web', 'auth'])->match(['GET', 'POST'], '/__test/failing', fn () => throw new RuntimeException('Private detail.'));
    Route::middleware(['web', 'auth'])->get('/__test/get-only', fn () => 'ok');
    Route::middleware(['web', 'auth'])->get('/__test/moved', fn () => abort(409, headers: ['X-Inertia-Location' => '/elsewhere']));
    $headers = errorPageInertiaHeaders();
    $this->actingAs($user);

    $this->get('/__test/failing', $headers)->assertInternalServerError()->assertJsonPath('props.isRetryable', true);
    $this->post('/__test/failing', [], $headers)->assertInternalServerError()
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.isRetryable', false)
        ->assertDontSee('Private detail.');
    // A full-page form post still goes back with a toast, so a reload never re-sends it.
    $this->from('/dashboard')->post('/__test/failing')->assertStatus(303)->assertRedirect(url('/dashboard'));
    $this->post('/__test/get-only', [], $headers)->assertStatus(405)->assertHeader('Allow')
        ->assertJsonPath('component', 'errors/error-page');
    $this->get('/__test/moved', $headers)->assertStatus(409)->assertHeader('X-Inertia-Location', '/elsewhere');
});
