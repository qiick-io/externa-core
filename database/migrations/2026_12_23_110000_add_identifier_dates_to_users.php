<?php

declare(strict_types=1);

use App\Services\Users\UserIdentifierDatesService;
use Database\Migrations\Support\LockWaitLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Since when each account has its email and username, so an export leaves out what concerns an
 * earlier holder. The database keeps the dates, because during a deploy or after a rollback the
 * previous release writes users without them (UserIdentifierDatesService).
 */
return new class extends Migration
{
    /** Each step commits on its own, so no lock on the accounts lasts longer than one step. */
    public $withinTransaction = false;

    public function up(): void
    {
        LockWaitLimit::run($this->addDates(...));
    }

    private function addDates(): void
    {
        foreach (['email', 'username'] as $field) {
            // A run that stopped halfway finds the first one.
            if (! Schema::hasColumn('users', "{$field}_set_at")) {
                Schema::table('users', static fn (Blueprint $table) => $table->dateTime("{$field}_set_at")->nullable()->instant());
            }
        }

        if (! Schema::hasTable(UserIdentifierDatesService::INSTALLATIONS_TABLE)) {
            Schema::create(UserIdentifierDatesService::INSTALLATIONS_TABLE, static function (Blueprint $table): void {
                $table->id();
                $table->dateTime('completed_at');
            });
        }

        if (! app(UserIdentifierDatesService::class)->install()) {
            Log::warning(UserIdentifierDatesService::DENIED_MESSAGE);
        }
    }

    public function down(): void
    {
        app(UserIdentifierDatesService::class)->uninstall();
        Schema::dropIfExists(UserIdentifierDatesService::INSTALLATIONS_TABLE);

        foreach (['email_set_at', 'username_set_at'] as $column) {
            Schema::table('users', static fn (Blueprint $table) => $table->dropColumn($column));
        }
    }
};
