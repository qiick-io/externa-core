<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\LockWaitLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Since when each account has its email and username, so an export leaves out what concerns an
 * earlier holder. The database keeps the dates, because during a deploy or after a rollback the
 * previous release writes users without them.
 *
 * Older activity cannot prove the dates, because the entry of the last change may have been purged,
 * so every existing account starts at this migration.
 */
return new class extends Migration
{
    /** MySQL and MariaDB: no TRIGGER privilege, or binary logging without the right to create one. */
    private const array DENIED_ERROR_CODES = [1142, 1227, 1419];

    private const string DENIED_SQL_STATE = '42501';

    /** Each step commits on its own, so no lock on the accounts lasts longer than one step. */
    public $withinTransaction = false;

    private const int BACKFILL_CHUNK = 5000;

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

        $this->dateNewAccounts();

        if (! $this->dateChanges()) {
            // Without a date the export lists no failed sign-ins, so a missed change shows nothing of an earlier holder.
            Log::warning('The database user may not create triggers, so data exports list no failed sign-ins of existing accounts until their email or username changes.');

            return;
        }

        $lastId = (int) DB::table('users')->max('id');

        for ($fromId = 1; $fromId <= $lastId; $fromId += self::BACKFILL_CHUNK) {
            foreach (['email', 'username'] as $field) {
                // Deleted accounts too: they keep their email until they are erased, and can be restored.
                DB::table('users')->whereBetween('id', [$fromId, $fromId + self::BACKFILL_CHUNK - 1])
                    ->whereNotNull($field)->whereNull("{$field}_set_at")
                    ->update(["{$field}_set_at" => now('UTC')]);
            }
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the dates of emails and usernames on application rollback: without them a data export could show what concerns an earlier holder.');
    }

    /** The default is UTC like every stored date, whatever the time zone of the session. */
    private function dateNewAccounts(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite cannot add such a default without rebuilding the table.
            DB::unprepared(<<<'SQL'
                create trigger if not exists users_fill_identifier_dates after insert on users
                when new.email_set_at is null
                begin
                    update users set email_set_at = current_timestamp,
                        username_set_at = case when new.username is null then null else current_timestamp end
                    where id = new.id;
                end
                SQL);

            return;
        }

        // On PostgreSQL, now() is the start of the transaction, which can be before the account got its email.
        $utcNow = DB::getDriverName() === 'pgsql' ? "(clock_timestamp() at time zone 'utc')" : '(utc_timestamp())';

        foreach (['email_set_at', 'username_set_at'] as $column) {
            DB::statement("alter table users alter column {$column} set default {$utcNow}");
        }
    }

    /** @return bool false when the database user may not create triggers */
    private function dateChanges(): bool
    {
        try {
            $this->createChangeTriggers();
        } catch (QueryException $failure) {
            if (! in_array($failure->errorInfo[1] ?? null, self::DENIED_ERROR_CODES, true) && ($failure->errorInfo[0] ?? null) !== self::DENIED_SQL_STATE) {
                throw $failure;
            }

            return false;
        }

        return true;
    }

    /** Dates a changed value, unless the statement sets the date itself as the user model does. */
    private function createChangeTriggers(): void
    {
        $this->dropChangeTriggers();

        if (DB::getDriverName() === 'sqlite') {
            foreach (['email', 'username'] as $field) {
                DB::unprepared(<<<SQL
                    create trigger users_date_{$field}_change after update of {$field} on users
                    when new.{$field} is not old.{$field} and new.{$field}_set_at is old.{$field}_set_at
                    begin
                        update users set {$field}_set_at = case when new.{$field} is null then null else current_timestamp end
                        where id = new.id;
                    end
                    SQL);
            }

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                create or replace function users_date_identifier_changes() returns trigger language plpgsql as $$
                begin
                    if new.email is distinct from old.email and new.email_set_at is not distinct from old.email_set_at then
                        new.email_set_at := clock_timestamp() at time zone 'utc';
                    end if;
                    if new.username is distinct from old.username and new.username_set_at is not distinct from old.username_set_at then
                        new.username_set_at := case when new.username is null then null else clock_timestamp() at time zone 'utc' end;
                    end if;
                    return new;
                end;
                $$;
                create trigger users_date_identifier_changes before update on users
                    for each row execute function users_date_identifier_changes();
                SQL);

            return;
        }

        // Compared as bytes: the collation treats some different addresses as equal.
        DB::unprepared(<<<'SQL'
            create trigger users_date_identifier_changes before update on users for each row
            begin
                if not (cast(new.email as binary) <=> cast(old.email as binary)) and (new.email_set_at <=> old.email_set_at) then
                    set new.email_set_at = utc_timestamp();
                end if;
                if not (cast(new.username as binary) <=> cast(old.username as binary)) and (new.username_set_at <=> old.username_set_at) then
                    set new.username_set_at = if(new.username is null, null, utc_timestamp());
                end if;
            end
            SQL);
    }

    private function dropChangeTriggers(): void
    {
        DB::unprepared(match (DB::getDriverName()) {
            'sqlite' => 'drop trigger if exists users_date_email_change; drop trigger if exists users_date_username_change',
            'pgsql' => 'drop trigger if exists users_date_identifier_changes on users; drop function if exists users_date_identifier_changes()',
            default => 'drop trigger if exists users_date_identifier_changes',
        });
    }
};
