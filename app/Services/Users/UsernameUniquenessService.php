<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;

/**
 * Case-insensitive username collision checks used before the lowercase mutator writes.
 *
 * Released installs on SQLite / PostgreSQL can hold case-variant rows; comparing the
 * normalised form here turns those into validation errors instead of unique-index 500s.
 */
final class UsernameUniquenessService
{
    /**
     * Whether another user already holds this normalised username (any casing).
     */
    public function isTaken(string $normalizedUsername, ?int $exceptUserId = null): bool
    {
        return User::query()
            ->when($exceptUserId !== null, fn ($query) => $query->whereKeyNot($exceptUserId))
            // raw-sql: reviewed — bound LOWER(username) compare; value already normalised
            ->whereRaw('LOWER(username) = ?', [$normalizedUsername])
            ->exists();
    }
}
