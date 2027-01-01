<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Users\UserEmailNormalisationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Users standard (.qiick/standards/users.md): one account per email whatever its case. The
 * model stores the canonical form, and the database refuses a case variant even from a raw
 * insert that bypasses the model. Conformance C78 proves the same on PostgreSQL and MySQL.
 */

/**
 * Inserts a users row without Eloquent, so neither the model mutator nor events run.
 */
function insertRawUser(string $email): void
{
    $attributes = User::factory()->make()->getAttributes();

    DB::table('users')->insert([
        ...$attributes,
        'public_id' => (string) Str::uuid(),
        'email' => $email,
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);
}

it('stores the email lower-cased and trimmed', function () {
    $user = User::factory()->create(['email' => '  Mario.Rossi@Example.COM ']);

    expect($user->refresh()->email)->toBe('mario.rossi@example.com');
});

it('finds PHP email collisions across database batches', function (): void {
    $first = User::factory()->create(['email' => 'cross-batch@example.com']);
    User::factory()->count(250)->create();
    insertRawUser("\tCROSS-BATCH@example.com");
    $second = DB::table('users')->orderByDesc('id')->first();

    expect(app(UserEmailNormalisationService::class)->caseDuplicateAccountGroups())->toBe([[
        ['id' => $first->id, 'public_id' => $first->public_id],
        ['id' => $second->id, 'public_id' => $second->public_id],
    ]]);
});

it('refuses a second account whose email differs only by case', function () {
    User::factory()->create(['email' => 'mario.rossi@example.com']);

    expect(fn () => User::factory()->create(['email' => 'Mario.Rossi@Example.com']))
        ->toThrow(QueryException::class);
});

it('refuses a case variant even from a raw insert that bypasses the model', function () {
    User::factory()->create(['email' => 'mario.rossi@example.com']);

    // Control: the raw row itself is valid, so the refusal below is the email's.
    insertRawUser('giulia.bianchi@example.com');

    expect(fn () => insertRawUser('MARIO.ROSSI@example.com'))->toThrow(QueryException::class);
});
