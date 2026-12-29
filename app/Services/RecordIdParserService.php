<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Validation\ValidationException;

/** Reads submitted record IDs, so a check never covers fewer records than the write. */
final class RecordIdParserService
{
    /** Browser forms send digits as strings. Any other type is refused rather than converted. */
    public static function parse(mixed $value): ?int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    /**
     * The IDs of a submitted list, in order.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     *
     * @throws ValidationException naming the first entry that is not a record ID
     */
    public static function parseList(array $values, string $field): array
    {
        $ids = [];

        foreach ($values as $key => $value) {
            $attribute = "{$field}.{$key}";
            $ids[] = self::parse($value)
                ?? throw ValidationException::withMessages([
                    $attribute => __('The :attribute must be a positive integer.', ['attribute' => $attribute]),
                ]);
        }

        return $ids;
    }
}
