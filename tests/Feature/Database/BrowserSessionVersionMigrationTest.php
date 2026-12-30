<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/*
 * Externa 1.5.19 adds users.browser_session_version. Rolling back the 1.6 migrations keeps it.
 */

it('keeps the session version column when the 1.6 email ownership migration rolls back', function (): void {
    $migration = require database_path('migrations/2026_12_23_000002_record_users_email_ownership_verification.php');

    $migration->down();

    expect(Schema::hasColumn('users', 'browser_session_version'))->toBeTrue()
        ->and(Schema::hasColumn('users', 'email_ownership_verified_at'))->toBeFalse();
});
