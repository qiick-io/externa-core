<?php

declare(strict_types=1);

namespace App\Actions\Users;

use Spatie\Activitylog\Models\Activity;

/** Retain event history while removing the erased subject's identifiers and recorded attributes. */
final class ScrubUserActivityAction
{
    /** @param list<string> $identifiers */
    public function execute(int $userId, string $morphClass, array $identifiers): int
    {
        $changed = 0;
        foreach (Activity::query()->lazyById() as $entry) {
            $wasSubject = $entry->subject_type === $morphClass && (int) $entry->subject_id === $userId;
            $wasCauser = $entry->causer_type === $morphClass && (int) $entry->causer_id === $userId;
            $properties = $wasSubject || $wasCauser
                ? []
                : $this->scrub($entry->properties?->all() ?? [], $identifiers, $userId);
            $entry->forceFill([
                'subject_type' => $wasSubject ? null : $entry->subject_type,
                'subject_id' => $wasSubject ? null : $entry->subject_id,
                'causer_type' => $wasCauser ? null : $entry->causer_type,
                'causer_id' => $wasCauser ? null : $entry->causer_id,
                'description' => str_ireplace($identifiers, '[erased]', $entry->description),
                'properties' => $properties,
            ]);

            if ($entry->isDirty()) {
                $entry->save();
                $changed++;
            }
        }

        return $changed;
    }

    /** @param list<string> $identifiers */
    private function scrub(mixed $value, array $identifiers, int $userId): mixed
    {
        if (! is_array($value)) {
            return is_string($value) ? str_ireplace($identifiers, '[erased]', $value) : $value;
        }

        foreach ($value as $key => $entry) {
            $value[$key] = is_string($key) && str_ends_with($key, 'user_id') && is_numeric($entry) && (int) $entry === $userId
                ? null
                : $this->scrub($entry, $identifiers, $userId);
        }

        return $value;
    }
}
