<?php

namespace App\Traits;

use Qiick\Audit\Concerns\LogsActivityTrait;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Default activity log configuration for application models. laravel-audit never logs a secret value.
 */
trait LogsApplicationActivityTrait
{
    use LogsActivityTrait;

    /**
     * Default activity log options for models using this trait.
     */
    protected function applicationActivityLogOptions(): LogOptions
    {
        return $this->auditActivityLogOptions();
    }
}
