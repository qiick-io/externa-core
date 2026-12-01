<?php

declare(strict_types=1);

use App\Exceptions\UserEmailCaseDuplicatesException;
use App\Models\User;
use App\Services\Users\UserEmailNormalisationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The released-schema step of the users standard (`2026_12_01_100000_make_users_email_case_insensitive`).
 * The release upgrade rehearsal proves the whole migration on real 1.x data; these tests prove
 * the stops and the rewrite on the engine under test.
 */

/**
 * Inserts a users row as Externa 1.5 could hold it: no model, so the email is stored as given.
 */
function insertLegacyUser(string $email, bool $isTrashed = false): int
{
    $attributes = User::factory()->make()->getAttributes();

    return (int) DB::table('users')->insertGetId([
        ...$attributes,
        'public_id' => (string) Str::uuid7(),
        'email' => $email,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
        'deleted_at' => $isTrashed ? now('UTC') : null,
    ]);
}

/**
 * Back to the 1.5 comparison on PostgreSQL and SQLite, where only case-exact emails collided.
 * Both engines run this DDL inside the test transaction.
 */
function dropCaseInsensitiveEmailIndex(): void
{
    DB::statement('DROP INDEX users_email_lower_unique');
}

function caseInsensitiveEmailMigration(): object
{
    return require database_path('migrations/2026_12_01_100000_make_users_email_case_insensitive.php');
}

it('stops before any change and names both accounts, a soft-deleted one too, when emails differ only by case', function () {
    if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
        $this->markTestSkipped('MySQL and MariaDB never held two emails that differ only by case.');
    }

    dropCaseInsensitiveEmailIndex();
    $liveUserId = insertLegacyUser('mario.rossi@example.com');
    $trashedUserId = insertLegacyUser('Mario.Rossi@Example.com', isTrashed: true);
    $unrelatedUserId = insertLegacyUser('Carla@Example.com');

    expect(fn () => caseInsensitiveEmailMigration()->up())
        ->toThrow(UserEmailCaseDuplicatesException::class, "id {$liveUserId} (public id");

    expect(fn () => caseInsensitiveEmailMigration()->up())
        ->toThrow(UserEmailCaseDuplicatesException::class, "id {$trashedUserId} (public id")
        ->and(DB::table('users')->where('id', $trashedUserId)->value('email'))->toBe('Mario.Rossi@Example.com')
        ->and(DB::table('users')->where('id', $unrelatedUserId)->value('email'))->toBe('Carla@Example.com');
});

it('stops on a pair only the database collation sees as one address', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Only the MySQL family `_ci` collations fold accents.');
    }

    // The leading space keeps them apart today; trimmed, utf8mb4_unicode_ci sees one address.
    $plainUserId = insertLegacyUser(' alice@example.test');
    $accentedUserId = insertLegacyUser('álice@example.test', isTrashed: true);

    expect(fn () => app(UserEmailNormalisationService::class)->normalise())
        ->toThrow(UserEmailCaseDuplicatesException::class, "id {$plainUserId} (public id")
        ->and(DB::table('users')->where('id', $plainUserId)->value('email'))->toBe(' alice@example.test')
        ->and(DB::table('users')->where('id', $accentedUserId)->exists())->toBeTrue();
});

it('names both accounts when the collation folds a pair that only PHP trimming exposes', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Only the MySQL family `_ci` collations fold accents.');
    }

    // SQL TRIM keeps the tab, PHP trim() removes it: only the write itself meets the collision.
    $tabbedUserId = insertLegacyUser("\talice@example.test");
    $accentedUserId = insertLegacyUser('álice@example.test', isTrashed: true);

    expect(fn () => app(UserEmailNormalisationService::class)->normalise())
        ->toThrow(UserEmailCaseDuplicatesException::class, "id {$accentedUserId} (public id")
        ->and(DB::table('users')->where('id', $tabbedUserId)->value('email'))->toBe("\talice@example.test");
});

it('keeps email addresses out of the report', function () {
    insertLegacyUser('private.person@example.com');
    insertLegacyUser(' private.person@example.com');

    try {
        app(UserEmailNormalisationService::class)->assertNoCaseDuplicates();
    } catch (UserEmailCaseDuplicatesException $exception) {
        expect($exception->getMessage())->not->toContain('private.person')
            ->and($exception->getMessage())->not->toContain('example.com');

        return;
    }

    $this->fail('The duplicate accounts were not reported.');
});

it('lower-cases and trims stored emails, drops reset tokens under both spellings, and a second run changes nothing', function () {
    $legacyUserId = insertLegacyUser(' Giulia.Bianchi@Example.COM');
    // One token under each spelling: the canonical one may belong to another, deleted account.
    DB::table('password_reset_tokens')->insert([
        ['email' => ' Giulia.Bianchi@Example.COM', 'token' => 'hashed-token', 'created_at' => now('UTC')],
        ['email' => 'giulia.bianchi@example.com', 'token' => 'other-hashed-token', 'created_at' => now('UTC')],
    ]);
    $emailNormalisation = app(UserEmailNormalisationService::class);

    expect($emailNormalisation->normalise())->toBe(1)
        ->and(DB::table('users')->where('id', $legacyUserId)->value('email'))->toBe('giulia.bianchi@example.com')
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and($emailNormalisation->normalise())->toBe(0);
});

it('adds the lower(email) index without rebuilding the table on PostgreSQL and SQLite', function () {
    if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
        $this->markTestSkipped('MySQL and MariaDB compare through the column collation.');
    }

    dropCaseInsensitiveEmailIndex();
    caseInsensitiveEmailMigration()->up();

    expect(Schema::hasIndex('users', 'users_email_lower_unique'))->toBeTrue()
        ->and(Schema::hasIndex('users', 'users_email_unique'))->toBeTrue();
});

it('refuses a case-sensitive MySQL email collation before any write', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Collation is a MySQL family concern.');
    }

    DB::statement('ALTER TABLE users MODIFY email VARCHAR(255) COLLATE utf8mb4_bin NOT NULL');

    try {
        expect(fn () => app(UserEmailNormalisationService::class)->normalise())
            ->toThrow(RuntimeException::class, 'case-sensitive collation utf8mb4_bin');
    } finally {
        DB::statement('ALTER TABLE users MODIFY email VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL');
    }
});
