<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use Tests\Support\AuditHistoryFixtures;

/**
 * 2026_12_27_000000 on entries sealed before laravel-audit kept chain evidence: it keeps every
 * hash and hold, a run after a committed backfill changes nothing, and a gap that a purge of the
 * previous release left verifies once a person has reviewed it. Runs with tests/Upgrade on the
 * configured database.
 */
beforeEach(function (): void {
    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0, Artisan::output());
    useSharedLockStore();
});

/** Sealed entries without evidence, one under a hold written with SQL as the earlier release documented. */
function sealedEntriesWithHold(): void
{
    AuditHistoryFixtures::sealedEntriesWithoutEvidence();
    DB::table('activity_log')->where('description', 'sealed entry 4')->update(['retain_until' => now('UTC')->addYear()->startOfSecond()]);
}

test('the evidence migration keeps the hashes and holds of sealed entries and verifies them', function (): void {
    sealedEntriesWithHold();
    $columns = ['id', 'public_id', 'chain_key', 'chain_position', 'content_hash', 'previous_hash', 'retain_until'];
    $before = DB::table('activity_log')->orderBy('id')->get($columns)->toArray();
    $existingIds = array_column($before, 'id');

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

    // The migration seals one `chain-evidence-initialised` entry onto the chain and leaves the others as they were.
    expect(DB::table('activity_log')->whereIn('id', $existingIds)->orderBy('id')->get($columns)->toArray())->toEqual($before)
        ->and(DB::table('activity_log')->whereNotIn('id', $existingIds)->pluck('event')->all())->toBe(['chain-evidence-initialised'])
        ->and(DB::table('activity_log')->whereNotNull('chain_position')->whereNull('retention_digest')->exists())->toBeFalse()
        ->and(DB::table('audit_chain_evidence')->where('kind', 'historical-gap')->exists())->toBeFalse()
        ->and(Artisan::call('audit:verify'))->toBe(2, Artisan::output())
        ->and(AuditHistoryFixtures::acknowledgeInitialisations())->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});

test('a run after the backfill committed but before the migration was recorded changes nothing', function (): void {
    sealedEntriesWithHold();
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    $digests = DB::table('activity_log')->orderBy('id')->pluck('retention_digest', 'id')->all();
    $evidence = DB::table('audit_chain_evidence')->orderBy('chain_partition')->orderBy('first_position')->get()->toArray();
    // The insert into the migrations table failed after the backfill had committed.
    DB::table('migrations')->where('migration', AuditHistoryFixtures::EVIDENCE_MIGRATION)->delete();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

    expect(Schema::hasColumn('activity_log', 'retention_digest'))->toBeTrue()
        ->and(DB::table('activity_log')->orderBy('id')->pluck('retention_digest', 'id')->all())->toBe($digests)
        ->and(DB::table('audit_chain_evidence')->orderBy('chain_partition')->orderBy('first_position')->get()->toArray())->toEqual($evidence)
        ->and(DB::table('migrations')->where('migration', AuditHistoryFixtures::EVIDENCE_MIGRATION)->exists())->toBeTrue()
        ->and(AuditHistoryFixtures::acknowledgeInitialisations())->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});

test('a purge before the upgrade leaves a gap that awaits review and verifies once reviewed', function (): void {
    [$firstPosition, $lastPosition] = AuditHistoryFixtures::upgradedChainWithPurgeHistory();
    $organisationId = Organisation::query()->firstOrFail()->id;

    $report = AuditHistoryFixtures::verifyReport();
    expect(Artisan::call('audit:verify'))->toBe(1)
        ->and($report['breaks'])->toBe([])
        ->and($report['reviews'])->toHaveKey($organisationId)
        ->and($lastPosition - $firstPosition + 1)->toBe(AuditHistoryFixtures::PURGED_ENTRIES)
        ->and($report['reviews'][$organisationId])->toHaveCount(1)
        ->and($report['reviews'][$organisationId][0])->toMatchArray([
            'organisation_id' => $organisationId, 'first_position' => $firstPosition, 'last_position' => $lastPosition,
        ]);

    $reviewer = User::factory()->create();
    Audit::acknowledgeHistoricalGaps($organisationId, [$firstPosition], 'Matches the retention purge in the backup from before the upgrade.', $reviewer);

    $report = AuditHistoryFixtures::verifyReport();
    expect($report['breaks'])->toBe([])
        ->and($report['reviews'])->toBe([])
        ->and($report['historical_gaps'])->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(2, Artisan::output())
        ->and(AuditHistoryFixtures::acknowledgeInitialisations())->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});
