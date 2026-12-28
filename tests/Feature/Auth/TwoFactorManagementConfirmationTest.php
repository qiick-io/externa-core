<?php

declare(strict_types=1);

use App\Http\Middleware\RequireFactorConfirmationMiddleware;
use App\Models\FactorConfirmation;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyVerified;
use PragmaRX\Google2FA\Google2FA;

/*
 * Managing a confirmed authenticator needs the authenticator (or a passkey) on top of the password,
 * confirmed for the one change shown on the confirmation page.
 */

beforeEach(function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->challengeOf = function (TestResponse $response): string {
        parse_str((string) parse_url((string) ($response->headers->get('Location') ?? $response->json('redirect')), PHP_URL_QUERY), $query);

        return (string) ($query['challenge'] ?? '');
    };
    // Each confirmation uses a new code: Fortify refuses a code it has already accepted.
    $this->confirm = function (TestResponse $challenge, array $input = []): TestResponse {
        $this->travel(91)->seconds();

        return $this->post(route('two-factor-confirmation.store'), [
            'challenge' => ($this->challengeOf)($challenge), 'password' => 'password',
            'code' => (new Google2FA)->getCurrentOtp($this->secret), ...$input,
        ]);
    };
});

it('refuses to manage a confirmed authenticator with a password confirmation alone', function (): void {
    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));
    $this->delete(route('two-factor.disable'))->assertRedirectContains(route('two-factor-confirmation.show'));

    $user = $this->user->fresh();
    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->recoveryCodes())->toBe(['code-one', 'code-two']);
});

it('allows managing the authenticator after the password and a current code', function (): void {
    ($this->confirm)($this->getJson(route('two-factor.recovery-codes')))->assertRedirect(route('security.edit'));
    $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson(['code-one', 'code-two']);

    ($this->confirm)($this->delete(route('two-factor.disable')));
    $this->delete(route('two-factor.disable'))->assertRedirect();

    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('rejects a wrong code, a wrong password or an unknown challenge', function (array $input): void {
    ($this->confirm)($this->getJson(route('two-factor.recovery-codes')), $input)->assertSessionHasErrors();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
})->with([
    'wrong code' => [['code' => '000000']],
    'wrong password' => [['password' => 'not-the-password']],
    'unknown challenge' => [['challenge' => str_repeat('a', 40)]],
]);

it('expires the factor confirmation after five minutes', function (): void {
    ($this->confirm)($this->getJson(route('two-factor.recovery-codes')));
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();

    $this->travel(RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS + 1)->seconds();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('keeps enrolling a first authenticator possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $this->post(route('two-factor.enable'))->assertRedirect();
    $this->getJson(route('two-factor.qr-code'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    $secret = decrypt($user->fresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    // The code just entered confirms the factor, so the new recovery codes show at once.
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();
});

it('counts a passkey confirmation for the shown change, but not a passkey sign-in or an ordinary confirmation', function (string $route, bool $hasChallenge, bool $isConfirmed): void {
    $this->skipUnlessFortifyFeature(Features::passkeys());
    $passkey = $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => 'cred-step-up-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred-step-up', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    $challenge = ($this->challengeOf)($this->getJson(route('two-factor.recovery-codes')));
    $request = Request::create('/', 'POST', $hasChallenge ? ['challenge' => $challenge] : []);
    $request->setLaravelSession(app('session.store'));
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName($route));
    app()->instance('request', $request);

    PasskeyVerified::dispatch($this->user, $passkey);

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus($isConfirmed ? 200 : 423);
})->with([
    'confirmation of the change' => ['passkey.confirm', true, true],
    'ordinary confirmation' => ['passkey.confirm', false, false],
    'sign-in' => ['passkey.login', true, false],
]);

it('shows the change to confirm on the confirmation page', function (): void {
    $challenge = $this->delete(route('two-factor.disable'));

    $this->get(route('two-factor-confirmation.show', ['challenge' => ($this->challengeOf)($challenge)]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/confirm-password')
            ->where('requiresCode', true)->where('operation', 'disable'));
    $this->get(route('two-factor-confirmation.show'))->assertRedirect(route('security.edit'));
});

it('binds a confirmation to the change it was shown for', function (): void {
    $disable = $this->delete(route('two-factor.disable'));
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));

    // Confirming the first page does not turn into the change asked for last.
    ($this->confirm)($disable);
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));
    expect($this->user->fresh()->recoveryCodes())->toBe(['code-one', 'code-two']);

    $this->delete(route('two-factor.disable'))->assertRedirect();
    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('refuses to replace or reconfirm a confirmed authenticator', function (): void {
    $before = $this->user->fresh()->two_factor_secret;

    $this->post(route('two-factor.enable'))->assertForbidden();
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($this->secret)])->assertForbidden();

    expect($this->user->fresh()->two_factor_secret)->toBe($before);
    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('spends a confirmation once, also when the session is replayed', function (): void {
    ($this->confirm)($this->post(route('two-factor.regenerate-recovery-codes')));
    $confirmedSession = app('session.store')->all();

    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect();
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));
    $renewed = $this->user->fresh()->recoveryCodes();
    app('session.store')->replace($confirmedSession);
    app('session.store')->save();
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));

    expect($renewed)->not->toBe(['code-one', 'code-two'])
        ->and($this->user->fresh()->recoveryCodes())->toBe($renewed);
});

it('ends the confirmation when the factors change', function (): void {
    ($this->confirm)($this->getJson(route('two-factor.recovery-codes')));
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();

    $this->user->forceFill(['two_factor_secret' => encrypt((new Google2FA)->generateSecretKey())])->save();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('keeps confirmations in their own table, so no cache can lose or revive them', function (): void {
    ($this->confirm)($this->post(route('two-factor.regenerate-recovery-codes')));
    $confirmedSession = app('session.store')->all();

    // Cache maintenance, and a deployment without the database cache store, change nothing.
    Cache::store('array')->flush();
    Cache::store('database')->flush();
    config(['cache.stores.database' => null]);
    app('cache')->forgetDriver('database');
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect();
    expect($this->user->fresh()->recoveryCodes())->not->toBe(['code-one', 'code-two']);

    app('session.store')->replace($confirmedSession);
    app('session.store')->save();
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirectContains(route('two-factor-confirmation.show'));
});

it('prunes expired factor confirmations in batches, on one server, with a dry run', function (): void {
    FactorConfirmation::issue($this->user, 'read', 'factors', null, RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS);
    FactorConfirmation::issue($this->user, 'read', 'factors', null, RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS);
    $this->travel(RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS + 1)->seconds();
    FactorConfirmation::issue($this->user, 'read', 'factors', null, RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS);

    $this->artisan('model:prune', ['--model' => [FactorConfirmation::class], '--pretend' => true])->assertSuccessful();
    expect(FactorConfirmation::query()->count())->toBe(3);
    $this->artisan('model:prune', ['--model' => [FactorConfirmation::class], '--chunk' => 1])->assertSuccessful();

    // The live confirmation stays.
    expect(FactorConfirmation::query()->count())->toBe(1);
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune')
        && str_contains((string) $event->command, 'FactorConfirmation'));
    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('keeps renewed recovery codes off the page and behind a new confirmation', function (): void {
    ($this->confirm)($this->post(route('two-factor.regenerate-recovery-codes')));
    $this->from(route('security.edit'))->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(route('security.edit'));
    $renewed = $this->user->fresh()->recoveryCodes();

    // No page, history entry or session flash carries the codes.
    $this->get(route('security.edit'))->assertInertia(fn (Assert $page) => $page->missing('renewedRecoveryCodes'));
    expect(json_encode(app('session.store')->all()))->not->toContain($renewed[0]);

    // Reading them is a read like any other: confirm first, then the JSON endpoint, never stored.
    $read = $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
    ($this->confirm)($read);
    $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson($renewed)
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('keeps the authenticator secrets out of Inertia DevTools recordings', function (string $route): void {
    $path = ltrim((string) parse_url(route($route), PHP_URL_PATH), '/');

    expect(collect(config('inertia.devtools.except'))->contains(fn (string $pattern): bool => Str::is($pattern, $path)))->toBeTrue();
})->with(['two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes']);

it('derives the DevTools exclusions from the registered routes, also under a Fortify prefix', function (): void {
    $routes = new RouteCollection;
    foreach (RequireFactorConfirmationMiddleware::SECRET_ROUTES as $name) {
        $routes->add((new LaravelRoute(['GET'], 'account/user/'.str_replace('.', '-', $name), fn () => null))->name($name));
    }

    $patterns = RequireFactorConfirmationMiddleware::devToolsExclusions($routes);

    foreach (RequireFactorConfirmationMiddleware::SECRET_ROUTES as $name) {
        expect(Request::create('/account/user/'.str_replace('.', '-', $name))->is(...$patterns))->toBeTrue();
    }
    expect(Request::create('/account/user/profile')->is(...$patterns))->toBeFalse();
});
