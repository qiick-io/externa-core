<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\BrowserSessionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
});

it('renders Settings → Sessions for the signed-in user', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('sessions.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/sessions')
            ->has('sessions'));
});

it('lists database sessions when the session driver is database', function (): void {
    Config::set('session.driver', 'database');
    Config::set('session.connection', null);
    Config::set('session.table', 'sessions');

    $user = User::factory()->create();
    $sessionId = 'current-session-fixture';

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.9',
        'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/120.0.0.0',
        'payload' => '',
        'last_activity' => now()->getTimestamp(),
    ]);

    $sessions = app(BrowserSessionService::class)->sessionsFor($user, $sessionId, 20);

    expect($sessions)->toHaveCount(1)
        ->and($sessions[0]->isCurrentDevice)->toBeTrue()
        ->and($sessions[0]->browser)->toBe('Chrome')
        ->and($sessions[0]->platform)->toBe('macOS');
});

it('revokes another browser session and keeps the current one', function (bool $shouldRevokeAllOthers): void {
    Config::set('session.driver', 'database');
    Config::set('session.connection', null);
    Config::set('session.table', 'sessions');

    $user = User::factory()->create();
    $otherSessionId = 'other-session-fixture';

    DB::table('sessions')->insert([
        'id' => $otherSessionId,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.10',
        'user_agent' => 'Mozilla/5.0 (Macintosh) Chrome/120.0.0.0',
        'payload' => '',
        'last_activity' => now()->subHour()->getTimestamp(),
    ]);

    $url = $shouldRevokeAllOthers
        ? route('sessions.destroy-others')
        : route('sessions.destroy', app(BrowserSessionService::class)->publicId($otherSessionId));

    $this->actingAs($user)->withSession([
        Auth::guard('web')->getName() => $user->id,
        'auth.password_confirmed_at' => time(),
    ])->deleteJson($url)->assertStatus(423);

    $this->confirmSensitiveRequests();
    $this->delete($url)
        ->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('id', $otherSessionId)->exists())->toBeFalse();
})->with([
    'one session' => [false],
    'all other sessions' => [true],
]);

it('binds a session revocation proof to the selected browser and consumes it once', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $sessions = app(BrowserSessionService::class);
    foreach (['selected-browser', 'another-browser'] as $sessionId) {
        DB::table('sessions')->insert(['id' => $sessionId, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->unix()]);
    }

    $selected = route('sessions.destroy', $sessions->publicId('selected-browser'));
    $another = route('sessions.destroy', $sessions->publicId('another-browser'));
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $challenge = $this->deleteJson($selected)->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');

    $headers = ['X-Identity-Confirmation' => $proof];
    $this->deleteJson($another, headers: $headers)->assertStatus(423);
    $this->deleteJson($selected, headers: $headers)->assertRedirect(route('sessions.index'));
    $this->deleteJson($selected, headers: $headers)->assertStatus(423);
    $this->assertDatabaseHas('sessions', ['id' => 'another-browser']);
    $this->assertDatabaseMissing('sessions', ['id' => 'selected-browser']);
});

it('pages the session list and keeps sign-out of other browsers beyond page one', function (): void {
    Config::set('session.driver', 'database');
    Config::set('session.connection', null);
    Config::set('session.table', 'sessions');

    $user = User::factory()->create();
    foreach (range(1, 11) as $index) {
        DB::table('sessions')->insert([
            'id' => 'fixture-session-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => now()->getTimestamp() - $index,
        ]);
    }

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('sessions.index', ['per_page' => 10, 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/sessions')
            ->where('sessions.total', 11)
            ->where('sessions.data.0.publicId', hash('sha256', 'fixture-session-11'))
            ->where('hasOtherSessions', true));

    $oldest = app(BrowserSessionService::class)->publicId('fixture-session-11');
    expect(app(BrowserSessionService::class)->sessionIdFor($user, $oldest))->toBe('fixture-session-11');
});
