<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Allocates the durable identity used by the forward and rollback grant writers. */
trait HasResourceGrantSourceIdentityTrait
{
    protected static function bootHasResourceGrantSourceIdentityTrait(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('public_id') === null && $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'public_id')) {
                $model->setAttribute('public_id', (string) Str::uuid7());
            }
        });
    }
}
