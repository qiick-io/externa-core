<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Two or more accounts hold the same email once case and surrounding spaces are
 * ignored, so the case-insensitive unique constraint of the users standard cannot be
 * added. Merging or renaming accounts is the operator's decision, never the upgrade's.
 *
 * The message names the accounts by id and public id only: an email is personal data
 * and the message ends up in deploy logs.
 */
final class UserEmailCaseDuplicatesException extends RuntimeException
{
    /**
     * @param  list<list<array{id: int, public_id: string|null}>>  $duplicateAccountGroups
     */
    public static function forGroups(array $duplicateAccountGroups): self
    {
        $describedGroups = array_map(
            static fn (array $accounts): string => '['.implode(', ', array_map(
                static fn (array $account): string => "id {$account['id']} (public id ".($account['public_id'] ?? 'none').')',
                $accounts,
            )).']',
            $duplicateAccountGroups,
        );

        return new self(
            count($duplicateAccountGroups).' email address(es) belong to more than one account when case and surrounding spaces are ignored: '
            .implode('; ', $describedGroups)
            .'. No account was changed. In each group, give every account but one another email address (soft-deleted accounts count too), then run the upgrade again. Large sets of collisions are reported in batches.',
        );
    }
}
