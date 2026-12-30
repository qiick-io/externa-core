<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Database\Migrations\Support\LockWaitLimit;
use Illuminate\Database\Migrations\Migration;

/**
 * laravel-audit 1.0.0-rc.14 adds `retention_digest` to the activity table, creates `audit_chain_evidence`
 * and signs the retention state of existing sealed rows without changing their content hashes.
 *
 * Externa owns its activity_log table and does not load the package migrations, so it runs the
 * package's migration from here. Its backfill is one transaction. From rc.15 a run after a committed
 * backfill verifies the existing evidence and completes without changes, or stops when it does not verify.
 */
return new class extends Migration
{
    private const string PACKAGE_MIGRATION = '/database/migrations/2026_12_27_000000_create_audit_chain_evidence_table.php';

    public function getConnection(): ?string
    {
        return $this->package()->getConnection();
    }

    public function up(): void
    {
        LockWaitLimit::run(fn () => $this->package()->up());
    }

    public function down(): void
    {
        $this->package()->down();
    }

    /** The package's anonymous migration class, as its file returns it. */
    private function package(): mixed
    {
        return require InstalledVersions::getInstallPath('qiick/laravel-audit').self::PACKAGE_MIGRATION;
    }
};
