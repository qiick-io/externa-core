<?php

namespace App\Http\Requests\Collections;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\Concerns\AuthorizesCollectionRouteAccessTrait;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Models\Collection;
use App\Models\CollectionItem;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Validates bulk delete / restore / force-delete against collection items.
 */
class BulkItemActionRequest extends FormRequest
{
    use AuthorizesCollectionRouteAccessTrait;
    use AuthorizesWithPermissionTrait;

    /**
     * Require the permission that matches the requested bulk action.
     */
    public function authorize(): bool
    {
        $permission = match ($this->input('action')) {
            'restore' => PermissionEnum::CanRestoreCollections->value,
            'force_delete' => PermissionEnum::CanForceDeleteCollections->value,
            default => PermissionEnum::CanDeleteCollections->value,
        };

        $this->authorizePermission($permission);
        $this->authorizeCollectionAction($this->input('action') === 'restore'
            ? CollectionPermissionActionEnum::Update
            : CollectionPermissionActionEnum::Delete);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Collection $collection */
        $collection = $this->route('collection');

        return [
            'action' => ['required', 'string', Rule::in(['delete', 'restore', 'force_delete'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => [
                'integer',
                Rule::exists('collections_items', 'id')->where(
                    'collection_id',
                    $collection->id,
                ),
                $this->visibleItemRule($collection),
            ],
        ];
    }

    /** An item hidden from the person answers like one that does not exist. */
    private function visibleItemRule(Collection $collection): Closure
    {
        $ids = array_filter($this->array('ids'), is_numeric(...));
        $items = CollectionItem::withTrashed()->where('collection_id', $collection->id)->whereIn('id', $ids)->get()->keyBy('id');
        $ability = $this->input('action') === 'restore' ? 'update' : 'delete';

        return function (string $attribute, mixed $value, Closure $fail) use ($collection, $items, $ability): void {
            $item = is_numeric($value) ? $items->get((int) $value) : null;

            if ($item !== null && Gate::forUser($this->user())->inspect($ability, [$item, $collection])->status() === 404) {
                $fail('validation.exists')->translate();
            }
        };
    }
}
