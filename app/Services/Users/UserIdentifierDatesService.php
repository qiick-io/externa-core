<?php

declare(strict_types=1);

namespace App\Services\Users;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The database keeps `users.email_set_at` and `users.username_set_at`, so writes of a release that
 * does not know them (during a deploy or after a rollback) are dated too. Without its triggers a
 * date can go stale, so the app then gives none and the export lists no failed sign-ins at all.
 *
 * A completed installation is recorded last, in INSTALLATIONS_TABLE, so an interrupted one never
 * counts and the next `externa:upgrade` does it again. Scoped: looked up once per request or job.
 */
class UserIdentifierDatesService
{
    public const string DENIED_MESSAGE = 'The database user may not create triggers, so data exports leave out all failed sign-ins. Grant it the TRIGGER privilege on the users table (MySQL with binary logging also needs log_bin_trust_function_creators=1, PostgreSQL also CREATE on the schema), then run php artisan externa:upgrade again.';

    /** One row while the installation is complete. */
    public const string INSTALLATIONS_TABLE = 'user_identifier_date_installations';

    private const array CHANGE_TRIGGERS = [
        'sqlite' => ['users_date_email_change', 'users_date_username_change'],
        'default' => ['users_date_identifier_changes'],
    ];

    /** MySQL and MariaDB: no TRIGGER privilege, or binary logging without the right to create one. */
    private const array DENIED_ERROR_CODES = [1142, 1227, 1419];

    private const string DENIED_SQL_STATE = '42501';

    private ?bool $isKept = null;

    /**
     * Whether the triggers that date a changed email or username are there and every account had its
     * start. MySQL shows triggers only with the TRIGGER privilege.
     */
    public function isKept(): bool
    {
        if ($this->isKept !== null) {
            return $this->isKept;
        }

        $triggers = self::CHANGE_TRIGGERS[DB::getDriverName()] ?? self::CHANGE_TRIGGERS['default'];
        $installed = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'users')->whereIn('name', $triggers),
            'pgsql' => DB::table('pg_trigger')->whereRaw("tgrelid = to_regclass('users')")->where('tgenabled', '!=', 'D')->whereIn('tgname', $triggers),
            default => DB::table('information_schema.triggers')->whereRaw('trigger_schema = database()')->where('event_object_table', 'users')->whereIn('trigger_name', $triggers),
        };

        // Triggers first: before the migration there is no table to ask.
        return $this->isKept = $installed->useWritePdo()->count() === count($triggers)
            && DB::table(self::INSTALLATIONS_TABLE)->useWritePdo()->exists();
    }

    /**
     * Older activity cannot prove the dates, because the entry of the last change may have been
     * purged, so every existing account starts now. Safe to repeat after an interruption.
     *
     * @return bool false when the database user may not create triggers
     */
    public function install(): bool
    {
        $this->isKept = false;
        DB::table(self::INSTALLATIONS_TABLE)->delete();

        if (! $this->dateChanges()) {
            return false;
        }

        $this->dateNewAccounts();

        // Read once the triggers exist, so it covers every change they missed. A date they wrote meanwhile is later and stays.
        $startsAt = now('UTC');

        foreach (['email_set_at' => 'email', 'username_set_at' => 'username'] as $column => $field) {
            // Deleted accounts too: they keep their email until they are erased, and can be restored.
            DB::table('users')->whereNotNull($field)
                ->where(static fn (Builder $dates) => $dates->whereNull($column)->orWhere($column, '<', $startsAt))
                ->update([$column => $startsAt]);
        }

        DB::table(self::INSTALLATIONS_TABLE)->insert(['completed_at' => now('UTC')]);

        return $this->isKept = true;
    }

    public function uninstall(): void
    {
        $this->dropChangeTriggers();
        $this->isKept = false;

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('drop trigger if exists users_fill_identifier_dates');
        }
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
            // A refused statement aborts the PostgreSQL transaction around it, so it gets a savepoint.
            DB::getDriverName() === 'pgsql'
                ? DB::transaction($this->createChangeTriggers(...))
                : $this->createChangeTriggers();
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
}
