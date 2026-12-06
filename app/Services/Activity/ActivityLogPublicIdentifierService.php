<?php

declare(strict_types=1);

namespace App\Services\Activity;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Stable external ids for activity causers and subjects in the admin UI and export.
 *
 * Prefers `public_id`, then a `uuid` attribute (File, ApiKey), then a UUID primary key.
 * Integer database keys never leave this helper (v1.5.9 exported them; 1.6 uses UUIDs).
 */
final class ActivityLogPublicIdentifierService
{
    /**
     * A public UUID for the model, or null when none is available.
     */
    public function for(?Model $model): ?string
    {
        if ($model === null) {
            return null;
        }

        foreach (['public_id', 'uuid'] as $attribute) {
            if (! array_key_exists($attribute, $model->getAttributes())) {
                continue;
            }

            $value = $model->getAttribute($attribute);

            if (is_string($value) && Str::isUuid($value)) {
                return $value;
            }
        }

        $databaseKey = $model->getKey();

        return is_string($databaseKey) && Str::isUuid($databaseKey) ? $databaseKey : null;
    }
}
