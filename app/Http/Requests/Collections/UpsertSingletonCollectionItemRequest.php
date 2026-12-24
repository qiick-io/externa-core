<?php

namespace App\Http\Requests\Collections;

use App\Enums\PermissionEnum;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Models\Collection;
use App\Services\Collections\CollectionItemDataRuleBuilderService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * Validates upserting the single item of a singleton collection.
 */
class UpsertSingletonCollectionItemRequest extends FormRequest
{
    use AuthorizesWithPermissionTrait;

    /**
     * The global permission, then the grant for creating or changing the content, whichever applies.
     */
    public function authorize(): bool
    {
        $this->authorizePermission(PermissionEnum::CanEditCollections->value);

        /** @var Collection $collection */
        $collection = $this->route('collection');
        // Before validation, so its messages reveal nothing; the action checks again under a lock.
        Gate::forUser($this->user())->authorize('saveSingletonContent', [$collection, $collection->items()->first()]);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Collection $collection */
        $collection = $this->route('collection');

        abort_unless($collection->is_singleton, 404);

        $creating = $collection->items()->doesntExist();

        return [
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
            ...app(CollectionItemDataRuleBuilderService::class)->rules(
                $collection,
                $creating,
                null,
                is_array($this->input('data')) ? $this->input('data') : [],
            ),
        ];
    }

    /**
     * Attach after-validation hooks for singleton item data constraints.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var Collection $collection */
            $collection = $this->route('collection');
            $data = $this->input('data');
            if (! is_array($data)) {
                return;
            }
            app(CollectionItemDataRuleBuilderService::class)->assertKnownKeysOnly($collection, $data);
        });
    }
}
