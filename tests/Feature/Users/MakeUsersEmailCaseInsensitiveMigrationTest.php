<?php

declare(strict_types=1);

use App\Exceptions\UserEmailCaseDuplicatesException;
use App\Models\User;
use App\Services\Users\UserEmailNormalisationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The released-schema step of the users standard (`2026_12_01_100000_make_users_email_case_insensitive`).
 * A leading space keeps a legacy duplicate apart under every engine's constraint, so these rows can
 * be inserted without DDL; the release upgrade rehearsal proves the whole migration on real 1.x data.
 */

/**
 * Inserts a users row as Externa 1.5 could hold it: no model, so the email is stored as given.
 */
function insertLegacyUser(string $email): int
{
    $attributes = User::factory()->make()->getAttributes();

    return (int) DB::table('users')->insertGetId([
        ...$attributes,
        'public_id' => (string) Str::uuid7(),
        'email' => $email,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);
}

it('stops before any change and names the accounts when two share an email in another case', function () {
    $firstUserId = insertLegacyUser('mario.rossi@example.com');
    $secondUserId = insertLegacyUser(' Mario.Rossi@Example.com');
    $untouchedUserId = insertLegacyUser('Giulia@Example.com');
    $migration = require database_path('migrations/2026_12_01_100000_make_users_email_case_insensitive.php');

    expect(fn () => $migration->up())->toThrow(
        UserEmailCaseDuplicatesException::class,
        "id {$firstUserId} (public id",
    );

    expect(fn () => $migration->up())->toThrow(UserEmailCaseDuplicatesException::class, "id {$secondUserId} (public id")
        ->and(DB::table('users')->where('id', $secondUserId)->value('email'))->toBe(' Mario.Rossi@Example.com')
        ->and(DB::table('users')->where('id', $untouchedUserId)->value('email'))->toBe('Giulia@Example.com');
});

it('keeps email addresses out of the report', function () {
    insertLegacyUser('private.person@example.com');
    insertLegacyUser(' PRIVATE.person@example.com');

    try {
        app(UserEmailNormalisationService::class)->assertNoCaseDuplicates();
    } catch (UserEmailCaseDuplicatesException $exception) {
        expect($exception->getMessage())->not->toContain('private.person')
            ->and($exception->getMessage())->not->toContain('example.com');

        return;
    }

    $this->fail('The duplicate accounts were not reported.');
});

it('lower-cases and trims stored emails, and a second run changes nothing', function () {
    $legacyUserId = insertLegacyUser(' Giulia.Bianchi@Example.COM');
    $emailNormalisation = app(UserEmailNormalisationService::class);

    expect($emailNormalisation->normaliseStoredEmails())->toBeGreaterThanOrEqual(1)
        ->and(DB::table('users')->where('id', $legacyUserId)->value('email'))->toBe('giulia.bianchi@example.com')
        ->and($emailNormalisation->normaliseStoredEmails())->toBe(0);
});
