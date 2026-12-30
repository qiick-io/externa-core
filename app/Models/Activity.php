<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Activity\ActivitySchemaService;
use Qiick\Audit\Models\Activity as AuditActivity;

/**
 * An entry of the activity log.
 *
 * `subject_ref` and `causer_ref` hold every kind of key as text. Integer keys are also written to
 * the `subject_id` and `causer_id` columns of 1.5, which the queries and an earlier release read.
 *
 * @property int|null $subject_id
 * @property int|null $causer_id
 * @property string|null $subject_ref
 * @property string|null $causer_ref
 */
class Activity extends AuditActivity
{
    private const array INTEGER_KEY_COLUMNS = ['subject_ref' => 'subject_id', 'causer_ref' => 'causer_id'];

    /** @return array<string, mixed> */
    protected function getAttributesForInsert(): array
    {
        foreach (self::INTEGER_KEY_COLUMNS as $reference => $integerKey) {
            $key = filter_var($this->attributes[$reference] ?? null, FILTER_VALIDATE_INT);
            $this->attributes[$integerKey] = $key === false ? null : $key;
        }

        return app(ActivitySchemaService::class)->storable($this->getTable(), parent::getAttributesForInsert());
    }
}
