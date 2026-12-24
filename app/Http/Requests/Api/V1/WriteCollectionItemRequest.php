<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Enums\CollectionPermissionActionEnum;
use App\Http\Requests\Concerns\AuthorizesApiCollectionBatchTrait;
use App\Services\Collections\CollectionItemDataRuleBuilderService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the envelope of `POST /api/v1/collections/{slug}/items` and `PATCH .../items/{item}`.
 *
 * A body that is not valid JSON has no `data`, so it is refused here instead of creating an empty
 * item. The item actions validate the field values themselves.
 */
class WriteCollectionItemRequest extends FormRequest
{
    use AuthorizesApiCollectionBatchTrait;

    /**
     * Unknown slug (404), missing create or update grant or key scope (403).
     */
    public function authorize(): bool
    {
        $this->authorizeBatchAction($this->isMethod('POST') ? CollectionPermissionActionEnum::Create : CollectionPermissionActionEnum::Update);

        return true;
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'data' => ['present', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if (! CollectionItemDataRuleBuilderService::isFieldMap($value)) {
                    $fail(CollectionItemDataRuleBuilderService::fieldMapMessage());
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_fill_keys(['data.present', 'data.array'], CollectionItemDataRuleBuilderService::fieldMapMessage());
    }
}
