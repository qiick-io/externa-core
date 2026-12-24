<?php

namespace App\Http\Requests\Collections;

use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\Collections\Concerns\ValidatesCollectionFieldSettingsTrait;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Services\Collections\CollectionFieldStorageShapeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validates updating a collection field definition.
 */
class UpdateFieldRequest extends FormRequest
{
    use AuthorizesWithPermissionTrait;
    use ValidatesCollectionFieldSettingsTrait;

    /**
     * Authorization is enforced by collection route middleware.
     */
    public function authorize(): bool
    {
        $this->authorizePermission(PermissionEnum::CanEditCollections->value);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->coerceDisallowedTranslatable();

        if (! $this->has('settings')) {
            return;
        }

        $raw = $this->input('settings');
        if ($raw === null || $raw === '') {
            $this->merge(['settings' => null]);

            return;
        }

        if (is_array($raw)) {
            $this->merge(['settings' => $this->normalizeSettingsArray($raw)]);

            return;
        }

        if (! is_string($raw)) {
            $this->merge(['settings' => null]);

            return;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw ValidationException::withMessages([
                'settings' => __('Invalid JSON in settings.'),
            ]);
        }

        $this->merge([
            'settings' => is_array($decoded) ? $this->normalizeSettingsArray($decoded) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Collection $collection */
        $collection = $this->route('collection');
        /** @var CollectionField $field */
        $field = $this->route('field');

        return [
            'name' => [
                'sometimes',
                'string',
                'max:64',
                // Str::slug style (a-z0-9 + hyphens); underscores kept for legacy field keys.
                'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/',
                // A field that already has a reserved name keeps it: its other settings must stay editable.
                Rule::notIn(array_diff(CollectionField::RESERVED_NAMES, [$field->name])),
                Rule::unique('collections_fields', 'name')
                    ->where(fn ($q) => $q->where('collection_id', $collection->id))
                    ->ignore($field->id),
            ],
            'type' => ['sometimes', Rule::enum(FieldTypeEnum::class)],
            'translatable' => ['sometimes', 'boolean'],
            ...$this->fieldSettingsRules(
                FieldTypeEnum::tryFrom((string) $this->input('type')) ?? $field->type,
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.not_in' => __('This name is reserved for the item itself. Choose another one.')];
    }

    /**
     * Reject type / translatable storage-shape changes when the field already has content.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var CollectionField $field */
            $field = $this->route('field');
            $storageShape = app(CollectionFieldStorageShapeService::class);

            if (! $storageShape->hasStoredValues($field)) {
                return;
            }

            if ($this->filled('type') && $storageShape->isTypeChange($field, $this->input('type'))) {
                $validator->errors()->add('type', $storageShape->typeChangeBlockedMessage());
            }

            if ($this->has('translatable') && $storageShape->isTranslatableChange($field, $this->boolean('translatable'))) {
                $validator->errors()->add('translatable', $storageShape->translatableChangeBlockedMessage());
            }
        });
    }
}
