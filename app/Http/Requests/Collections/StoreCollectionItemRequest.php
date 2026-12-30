<?php

namespace App\Http\Requests\Collections;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\Concerns\AuthorizesCollectionRouteAccessTrait;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Models\Collection;
use App\Services\Collections\CollectionItemDataRuleBuilderService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates creating a new item in a content collection.
 */
class StoreCollectionItemRequest extends FormRequest
{
    use AuthorizesCollectionRouteAccessTrait;
    use AuthorizesWithPermissionTrait;

    /**
     * The global permission, then the grant on the collection: validation messages name its fields.
     */
    public function authorize(): bool
    {
        $this->authorizePermission(PermissionEnum::CanCreateCollections->value);
        $this->authorizeCollectionAction(CollectionPermissionActionEnum::Create);

        return true;
    }

    /**
     * Build dynamic validation rules from the collection field schema.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Collection $collection */
        $collection = $this->route('collection');

        return [
            'save_action' => ['sometimes', 'string', Rule::in(['stay', 'create_new', 'copy'])],
            ...app(CollectionItemDataRuleBuilderService::class)->rules(
                $collection,
                true,
                null,
                is_array($this->input('data')) ? $this->input('data') : [],
            ),
        ];
    }

    /**
     * Reject unknown field keys after base validation completes.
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
