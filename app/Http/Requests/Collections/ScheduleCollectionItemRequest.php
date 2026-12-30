<?php

declare(strict_types=1);

namespace App\Http\Requests\Collections;

use App\Http\Requests\Concerns\AuthorizesCollectionRouteAccessTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Validates scheduling (or clearing) the publish / unpublish times of a versioned item.
 *
 * Whether unpublish must follow publish depends on the workspace version, so the controller checks it.
 */
class ScheduleCollectionItemRequest extends FormRequest
{
    use AuthorizesCollectionRouteAccessTrait;

    /** What a MySQL or MariaDB TIMESTAMP column can hold in any session time zone; other databases store any date. */
    private const array TIMESTAMP_RANGE = ['after:1970-01-02', 'before:2038-01-18'];

    /**
     * Item writable by the actor (403 / 404), then the collection must be versioned (422).
     *
     * The versioning check has always answered before validation, so it stays ahead of `rules()`.
     */
    public function authorize(): bool
    {
        $this->authorizeItemWrite();
        abort_unless($this->routeCollection()->versioning, 422);

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $range = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? self::TIMESTAMP_RANGE : [];

        return [
            'publish_at' => ['nullable', 'date', ...$range],
            'unpublish_at' => ['nullable', 'date', ...$range],
            'clear' => ['sometimes', 'boolean'],
        ];
    }
}
