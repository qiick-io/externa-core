<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use App\Services\Authorization\LegacyAclStagingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Records the inputs to the initial grant derivation without publishing the cutover epoch. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('access_rollout_state', 'staged_acl_digest')) {
            Schema::table('access_rollout_state', function (Blueprint $table): void {
                $table->string('staged_acl_digest', 64)->nullable();
            });
        }

        if (! DB::connection()->pretending()) {
            DB::table('access_rollout_state')->where('id', 1)->where('cutover_epoch', 0)->whereNull('staged_acl_digest')
                ->update(['staged_acl_digest' => app(LegacyAclStagingService::class)->fingerprint(DB::connection())]);
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the resource grant staging evidence on rollback.');
    }
};
