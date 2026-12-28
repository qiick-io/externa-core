<?php

declare(strict_types=1);

use App\Models\Organisation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026_12_27_000000 on entries sealed before laravel-audit kept chain evidence: it keeps every
 * hash and hold, and a run after a committed backfill changes nothing. Runs with tests/Upgrade on
 * the configured database.
 */
const AUDIT_EVIDENCE_MIGRATION = '2026_12_27_000000_create_audit_chain_evidence_table';

function auditEvidenceMigration(): object
{
    return require database_path('migrations/'.AUDIT_EVIDENCE_MIGRATION.'.php');
}

/** Sealed entries as an installation before the evidence migration holds them, one under a hold written with SQL. */
function sealedEntriesWithoutEvidence(): void
{
    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0, Artisan::output());
    useSharedLockStore();
    $organisation = Organisation::query()->firstOrFail();

    foreach (range(1, 5) as $number) {
        activity()->performedOn($organisation)->log("sealed entry {$number}");
    }

    test()->travel(10)->minutes();
    expect(Artisan::call('audit:seal'))->toBe(0, Artisan::output())
        ->and(DB::table('activity_log')->where('description', 'like', 'sealed entry %')->whereNotNull('content_hash')->count())->toBe(5);
    // Back to the schema the earlier release had: no digest column and no evidence table.
    auditEvidenceMigration()->down();
    DB::table('migrations')->where('migration', AUDIT_EVIDENCE_MIGRATION)->delete();
    DB::table('activity_log')->where('description', 'sealed entry 2')->update(['retain_until' => now('UTC')->addYear()->startOfSecond()]);
}

test('the evidence migration keeps the hashes and holds of sealed entries and verifies them', function (): void {
    sealedEntriesWithoutEvidence();
    $columns = ['id', 'public_id', 'chain_key', 'chain_position', 'content_hash', 'previous_hash', 'retain_until'];
    $before = DB::table('activity_log')->orderBy('id')->get($columns)->toArray();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

    expect(DB::table('activity_log')->orderBy('id')->get($columns)->toArray())->toEqual($before)
        ->and(DB::table('activity_log')->whereNotNull('chain_position')->whereNull('retention_digest')->exists())->toBeFalse()
        ->and(DB::table('audit_chain_evidence')->where('kind', 'historical-gap')->exists())->toBeFalse()
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});

test('a run after the backfill committed but before the migration was recorded changes nothing', function (): void {
    sealedEntriesWithoutEvidence();
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    $digests = DB::table('activity_log')->orderBy('id')->pluck('retention_digest', 'id')->all();
    $evidence = DB::table('audit_chain_evidence')->orderBy('chain_partition')->orderBy('first_position')->get()->toArray();
    // The insert into the migrations table failed after the backfill had committed.
    DB::table('migrations')->where('migration', AUDIT_EVIDENCE_MIGRATION)->delete();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

    expect(Schema::hasColumn('activity_log', 'retention_digest'))->toBeTrue()
        ->and(DB::table('activity_log')->orderBy('id')->pluck('retention_digest', 'id')->all())->toBe($digests)
        ->and(DB::table('audit_chain_evidence')->orderBy('chain_partition')->orderBy('first_position')->get()->toArray())->toEqual($evidence)
        ->and(DB::table('migrations')->where('migration', AUDIT_EVIDENCE_MIGRATION)->exists())->toBeTrue()
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});
