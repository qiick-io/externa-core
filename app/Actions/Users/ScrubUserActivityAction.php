<?php

declare(strict_types=1);

namespace App\Actions\Users;

use Spatie\Activitylog\Models\Activity;

/** Retain event history while removing the erased subject's identifiers and recorded attributes. */
final class ScrubUserActivityAction
{
    private const array USER_REFERENCE_FIELDS = [
        'user_id', 'user_ids', 'userId', 'userIds', 'owner_id', 'ownerId',
        'created_by_user_id', 'updated_by_user_id', 'requested_by_user_id',
    ];

    private const array USER_ATTRIBUTE_FIELDS = [
        'email', 'username', 'user_public_id', 'userPublicId',
    ];

    /** @param list<string> $identifiers */
    public function execute(int $userId, string $morphClass, array $identifiers): int
    {
        $loginIdentifiers = array_map(fn (string $identifier): string => mb_strtolower(trim($identifier)), $identifiers);
        $changed = 0;
        foreach (Activity::query()->lazyById() as $entry) {
            $wasSubject = $entry->subject_type === $morphClass && (int) $entry->subject_id === $userId;
            $wasCauser = $entry->causer_type === $morphClass && (int) $entry->causer_id === $userId;
            $properties = $wasSubject || $wasCauser
                ? []
                : $this->scrub($entry->properties?->all(), $identifiers, $userId);
            $identifier = $properties['identifier'] ?? null;
            if ($entry->log_name === 'auth' && $entry->event === 'failed' && is_string($identifier)
                && in_array(mb_strtolower(trim($identifier)), $loginIdentifiers, true)) {
                $properties['identifier'] = null;
            }

            $entry->forceFill([
                'subject_type' => $wasSubject ? null : $entry->subject_type,
                'subject_id' => $wasSubject ? null : $entry->subject_id,
                'causer_type' => $wasCauser ? null : $entry->causer_type,
                'causer_id' => $wasCauser ? null : $entry->causer_id,
                'properties' => $properties,
                'attribute_changes' => $wasSubject
                    ? collect()
                    : $this->scrub($entry->attribute_changes?->all(), $identifiers, $userId),
            ]);

            if ($entry->isDirty()) {
                $entry->save();
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Only known structured fields identify accounts. Keep unrelated free text and network data.
     *
     * @param  list<string>  $identifiers
     * @param  array<array-key, mixed>|null  $values
     * @return array<array-key, mixed>|null
     */
    private function scrub(?array $values, array $identifiers, int $userId): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach ($values as $key => $value) {
            if (in_array($key, self::USER_REFERENCE_FIELDS, true)) {
                if (is_array($value)) {
                    $values[$key] = array_values(array_filter($value, fn (mixed $id): bool => ! $this->isSubjectId($id, $userId)));
                } elseif ($this->isSubjectId($value, $userId)) {
                    $values[$key] = null;
                }
            } elseif (in_array($key, self::USER_ATTRIBUTE_FIELDS, true) && is_string($value) && in_array($value, $identifiers, true)) {
                $values[$key] = null;
            } elseif (is_array($value)) {
                $values[$key] = $this->scrub($value, $identifiers, $userId);
            }
        }

        return $values;
    }

    private function isSubjectId(mixed $value, int $userId): bool
    {
        return $value === $userId || $value === (string) $userId;
    }
}
