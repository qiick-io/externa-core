<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Qiick\Audit\Audit;

/**
 * Activity sealed before laravel-audit kept chain evidence, and what the previous release's retention
 * purge did to it: it deleted the oldest entries of a chain without a receipt. The evidence migration
 * then records that range as a historical gap that awaits a review.
 */
final class AuditHistoryFixtures
{
    public const string EVIDENCE_MIGRATION = '2026_12_27_000000_create_audit_chain_evidence_table';

    /** The entries a purge of the previous release deleted: the oldest ones this fixture logs. */
    public const int PURGED_ENTRIES = 3;

    private const int PURGED_AGE_DAYS = 800;

    /** The schema of the earlier release, without evidence: sealing runs before, as it did there. */
    public static function sealedEntriesWithoutEvidence(int $entries = 5): void
    {
        $organisation = Organisation::query()->firstOrFail();

        foreach (range(1, $entries) as $number) {
            activity()->performedOn($organisation)->log("sealed entry {$number}");
        }

        foreach (range(1, self::PURGED_ENTRIES) as $number) {
            DB::table('activity_log')->where('description', "sealed entry {$number}")
                ->update(['created_at' => now('UTC')->subDays(self::PURGED_AGE_DAYS + self::PURGED_ENTRIES - $number)]);
        }

        test()->travel(10)->minutes();
        expect(Artisan::call('audit:seal'))->toBe(0, Artisan::output())
            ->and(DB::table('activity_log')->where('description', 'like', 'sealed entry %')->whereNotNull('content_hash')->count())->toBe($entries);
        self::evidenceMigration()->down();
        DB::table('migrations')->where('migration', self::EVIDENCE_MIGRATION)->delete();
    }

    /**
     * The purge of the previous release: the oldest entries go, and nothing records why.
     *
     * @return array{int, int} the first and last seal position it removed
     */
    public static function purgeOldestWithoutReceipt(): array
    {
        $purged = DB::table('activity_log')->whereIn('description', array_map(static fn (int $number): string => "sealed entry {$number}", range(1, self::PURGED_ENTRIES)));
        $positions = [(int) (clone $purged)->min('chain_position'), (int) (clone $purged)->max('chain_position')];
        $purged->delete();

        return $positions;
    }

    /**
     * Sealed entries a pre-upgrade purge removed, after the evidence migration.
     *
     * @return array{int, int} the first and last seal position of the gap
     */
    public static function upgradedChainWithPurgeHistory(): array
    {
        self::sealedEntriesWithoutEvidence();
        $positions = self::purgeOldestWithoutReceipt();
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

        return $positions;
    }

    public static function evidenceMigration(): object
    {
        return require database_path('migrations/'.self::EVIDENCE_MIGRATION.'.php');
    }

    /**
     * The operator's review after the upgrade: laravel-audit 1.0.0-rc.17 records each chain it signs
     * for the first time, and `audit:verify` exits 2 until a person acknowledges it.
     *
     * @return int the initialisations acknowledged
     */
    public static function acknowledgeInitialisations(): int
    {
        $reviewer = User::factory()->create();
        $acknowledged = 0;

        foreach (self::verifyReport()['initialisations'] ?? [] as $records) {
            foreach ($records as $record) {
                if ($record['is_acknowledged'] === false) {
                    Audit::acknowledgeChainInitialisation($record['organisation_id'], $record['sequence'], 'Matches the backup from before the upgrade.', $reviewer);
                    $acknowledged++;
                }
            }
        }

        return $acknowledged;
    }

    /** @return array<string, mixed> */
    public static function verifyReport(): array
    {
        Artisan::call('audit:verify', ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        return is_array($report) ? $report : [];
    }
}
