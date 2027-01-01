<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Organisation;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Enforce schema limits on the writer across every application entry point and replica. */
final class CollectionSchemaLimitService
{
    public const int COLLECTIONS_PER_INSTALLATION = 1000;

    public const int FIELDS_PER_COLLECTION = 500;

    /** @param Closure(): bool $insert */
    public function insertCollection(Connection $connection, Closure $insert): bool
    {
        // Include inactive and trashed rows so restoring a collection cannot bypass the ceiling.
        return $this->insert(
            $connection,
            $connection->table('collections'),
            self::COLLECTIONS_PER_INSTALLATION,
            __('This installation allows up to :limit collections, including trashed collections.', ['limit' => self::COLLECTIONS_PER_INSTALLATION]),
            $insert,
        );
    }

    /** @param Closure(): bool $insert */
    public function insertField(Connection $connection, int $collectionId, Closure $insert): bool
    {
        return $this->insert(
            $connection,
            $connection->table('collections_fields')->where('collection_id', $collectionId),
            self::FIELDS_PER_COLLECTION,
            __('A collection allows up to :limit field definitions, including layout groups.', ['limit' => self::FIELDS_PER_COLLECTION]),
            $insert,
        );
    }

    /** @param Closure(): bool $write */
    private function insert(Connection $connection, Builder $schema, int $maximum, string $message, Closure $write): bool
    {
        return $connection->transaction(function () use ($connection, $schema, $maximum, $message, $write): bool {
            // A no-op write on the installation's default organisation row also takes SQLite's
            // writer lock. Keep it through the insert so simultaneous replicas cannot overfill.
            $lock = $connection->table('organisations')->where('id', Organisation::DEFAULT_ID);
            $lock->update(['name' => new Expression('name')]);
            if ($lock->lockForUpdate()->first(['id']) === null) {
                throw new LogicException('Collection schema writes require the default organisation.');
            }

            // A locking read sees current rows on MySQL even if the caller opened its snapshot earlier.
            if ($schema->orderBy('id')->offset($maximum - 1)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['name' => $message]);
            }

            return $write();
        });
    }
}
