<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Durable progress and encrypted subject details for a resumable erasure. */
final class ErasureRequest extends Model
{
    use HasUuids;

    /** Everything is erased except activity under legal hold. */
    public const string STATUS_HELD = 'held';

    public $timestamps = false;

    protected $hidden = ['subject', 'subject_lookup'];

    protected function casts(): array
    {
        return [
            'subject' => 'encrypted:array',
            'steps' => 'array',
            'requested_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
