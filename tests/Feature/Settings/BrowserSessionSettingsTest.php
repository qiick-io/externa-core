<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\BrowserSessionService;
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

    $sessions = app(BrowserSessionService::class)->sessionsFor($user, $sessionId);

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

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete($url)
        ->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('id', $otherSessionId)->exists())->toBeFalse();
})->with([
    'one session' => [false],
    'all other sessions' => [true],
]);
