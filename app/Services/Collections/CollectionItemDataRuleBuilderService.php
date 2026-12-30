<?php

namespace App\Services\Collections;

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Services\Validation\StringLimitsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;

/**
 * Builds Laravel validation rules for collection item data payloads.
 */
class CollectionItemDataRuleBuilderService
{
    /** Whether the payload is an object keyed by field name; `{}` and `[]` are both an empty one. */
    public static function isFieldMap(mixed $data): bool
    {
        return is_array($data) && ($data === [] || ! array_is_list($data));
    }

    public static function fieldMapMessage(): string
    {
        return __('Send the field values as a JSON object in "data".');
    }

    public function __construct(
        private FieldValidationRuleEvaluatorService $validationRuleEvaluator,
        private CollectionLocaleResolverService $localeResolver,
        private FieldConditionEvaluatorService $conditionEvaluator,
        private BlocksFieldSchemaService $blocksFieldSchema,
    ) {}

    /**
     * False on the copy {@see withoutRequiredRules()} returns: presence rules are skipped.
     */
    private bool $isEnforcingRequired = true;

    /**
     * A copy that builds every type, format, length, option and unknown-key rule but no presence
     * rule (static, conditional, `validation_rules` required, nested block fields).
     *
     * For previews of a half-filled form (unsaved Live Preview): saving keeps the full rules.
     * A copy, not a flag on this instance, because the closures in the rules run later and
     * capture the builder they were built by.
     */
    public function withoutRequiredRules(): static
    {
        $builder = clone $this;
        $builder->isEnforcingRequired = false;

        return $builder;
    }

    /**
     * Validation rules for the full data payload on create or update.
     *
     * @param  array<string, mixed>|null  $data  Current request data for conditional required
     * @return array<string, mixed>
     */
    public function rules(Collection $collection, bool $creating, ?int $excludeItemId = null, ?array $data = null): array
    {
        $collection->loadMissing('fields');
        $data ??= [];

        $rules = [
            'data' => $creating ? ['present', 'array'] : ['sometimes', 'array'],
        ];

        foreach ($collection->fields as $field) {
            if ($field->isHiddenInForm() || $field->type->isNoData()) {
                continue;
            }

            // Parent group conditionally/statically hidden → children skip validation (FE hides whole subtree).
            if ($this->isHiddenByAncestorGroup($field, $collection, $data)) {
                continue;
            }

            $rules = array_merge($rules, $this->rulesForField($field, $creating, $excludeItemId, $data));
        }

        return $rules;
    }

    /**
     * Validation rules for an update that sends only some fields. Conditions read the merged item.
     * A field that was not sent and holds a value is not checked again; one that is required and
     * still empty is reported.
     *
     * @param  array<string, mixed>  $sent  The fields of the request
     * @param  array<string, mixed>  $merged  The item as it would be stored
     * @return array<string, mixed>
     */
    public function rulesForPartialUpdate(Collection $collection, int $itemId, array $sent, array $merged): array
    {
        $rules = $this->rules($collection, false, $itemId, $merged);

        foreach ($collection->fields as $field) {
            if (array_key_exists($field->name, $sent) || ! $this->hasStoredValue($field, $merged[$field->name] ?? null)) {
                continue;
            }

            $prefix = 'data.'.$field->name;
            $rules = array_filter(
                $rules,
                static fn (string $key): bool => $key !== $prefix && ! str_starts_with($key, $prefix.'.'),
                ARRAY_FILTER_USE_KEY,
            );
        }

        return $rules;
    }

    /**
     * The sent fields as they would be stored. Stored values of a locale that is no longer enabled are left out.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $merged
     * @return array<string, mixed>
     */
    public function partialUpdateData(Collection $collection, array $sent, array $merged): array
    {
        $data = array_intersect_key($merged, $sent);

        foreach ($collection->fields as $field) {
            if ($field->translatable && is_array($data[$field->name] ?? null) && is_array($sent[$field->name])) {
                $data[$field->name] = array_intersect_key(
                    $data[$field->name],
                    array_flip($this->allowedLocales()) + $sent[$field->name],
                );
            }
        }

        return $data;
    }

    private function hasStoredValue(CollectionField $field, mixed $value): bool
    {
        if ($field->translatable && is_array($value)) {
            return array_any($value, fn (mixed $localeValue): bool => $this->hasNonEmptyValue($localeValue));
        }

        return $this->hasNonEmptyValue($value);
    }

    /**
     * When a layout-group ancestor is effectively hidden, skip child validation
     * (matches FE group-field-renderer: hidden group drops whole subtree).
     *
     * @param  array<string, mixed>  $data
     */
    private function isHiddenByAncestorGroup(CollectionField $field, Collection $collection, array $data): bool
    {
        $groupName = data_get($field->settings, 'group');
        if (! is_string($groupName) || trim($groupName) === '') {
            return false;
        }

        $byName = $collection->fields->keyBy('name');
        $seen = [];

        while (is_string($groupName) && trim($groupName) !== '') {
            $groupName = trim($groupName);
            if (isset($seen[$groupName])) {
                break;
            }
            $seen[$groupName] = true;

            $parent = $byName->get($groupName);
            if (! $parent instanceof CollectionField) {
                break;
            }

            if ($this->conditionEvaluator->effectiveFlags($parent, $data)['hidden']) {
                return true;
            }

            $next = data_get($parent->settings, 'group');
            $groupName = is_string($next) ? $next : '';
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function rulesForField(CollectionField $field, bool $creating, ?int $excludeItemId, array $data): array
    {
        $prefix = 'data.'.$field->name;
        $presence = $this->presenceRule($field, $creating, $data);

        if ($field->translatable) {
            $allowedLocales = $this->allowedLocales();
            $isRequired = $this->fieldIsEffectivelyRequired($field, $data);
            $rules = [
                $prefix => [
                    $presence,
                    'array',
                    function (string $attribute, mixed $value, \Closure $fail) use ($allowedLocales, $isRequired): void {
                        if (! is_array($value)) {
                            return;
                        }

                        foreach (array_keys($value) as $locale) {
                            if (! is_string($locale) || ! in_array($locale, $allowedLocales, true)) {
                                $fail(__('Locale :locale is not enabled.', ['locale' => (string) $locale]));
                            }
                        }

                        if ($isRequired) {
                            $hasValue = false;
                            foreach ($allowedLocales as $locale) {
                                $localeValue = $value[$locale] ?? null;
                                if ($this->hasNonEmptyValue($localeValue)) {
                                    $hasValue = true;
                                    break;
                                }
                            }
                            if (! $hasValue) {
                                $fail(__('At least one locale must be filled.'));
                            }
                        }
                    },
                ],
            ];
            foreach ($allowedLocales as $locale) {
                $rules = array_merge(
                    $rules,
                    $this->rulesForTranslatableLocale(
                        $field,
                        $prefix.'.'.$locale,
                        false,
                        $excludeItemId,
                    )
                );
            }

            return $rules;
        }

        $rules = [
            $prefix => array_merge(
                [$presence],
                $this->nonTranslatableRules($field, $this->fieldIsEffectivelyRequired($field, $data), $excludeItemId),
            ),
        ];

        if (in_array($field->type, [
            FieldTypeEnum::Tag,
            FieldTypeEnum::Multiselect,
            FieldTypeEnum::CheckboxGroup,
            FieldTypeEnum::CheckboxGroupTree,
        ], true)) {
            $itemRules = ['string', 'max:1024'];
            $itemRules = array_merge($itemRules, $this->optionInRules($field), $this->tagPresetInRules($field));
            $rules[$prefix.'.*'] = $itemRules;
        }

        if ($field->type->isMultipleRelationType() && $field->type !== FieldTypeEnum::ManyToMany) {
            $rules[$prefix.'.*'] = ['integer', $this->relatedItemExistsRule($field)];
        }

        if ($field->type === FieldTypeEnum::ManyToMany) {
            $rules[$prefix][] = $this->manyToManyArrayRule($field);
        }

        if ($field->hasArrayStorage()
            && in_array($field->type, [FieldTypeEnum::Files, FieldTypeEnum::Image], true)) {
            $rules[$prefix.'.*'] = ['integer', Rule::exists('files', 'id')];
        }

        if ($field->type === FieldTypeEnum::M2a) {
            $rules[$prefix.'.*'] = ['array'];
            $rules[$prefix.'.*.related_collection_id'] = array_merge(
                ['required', 'integer', Rule::exists('collections', 'id')],
                $this->m2aAllowedCollectionRules($field),
            );
            $rules[$prefix.'.*.related_item_id'] = ['required', 'integer', Rule::exists('collections_items', 'id')];
            if ($dup = $this->rejectDuplicateEntriesRule($field, 'm2a')) {
                $rules[$prefix][] = $dup;
            }
        }

        if ($field->type === FieldTypeEnum::OneToMany) {
            if ($dup = $this->rejectDuplicateEntriesRule($field, 'ids')) {
                $rules[$prefix][] = $dup;
            }
        }

        if ($field->type === FieldTypeEnum::ManyToMany) {
            // manyToManyArrayRule already attached; append uniqueness when needed.
            if ($dup = $this->rejectDuplicateEntriesRule($field, 'm2m')) {
                $rules[$prefix][] = $dup;
            }
        }

        if ($field->type === FieldTypeEnum::Blocks) {
            $rules[$prefix.'.*'] = ['array'];
            $rules[$prefix.'.*.id'] = ['required', 'uuid'];
            $rules[$prefix.'.*.type'] = ['required', 'string'];
            $rules[$prefix.'.*.data'] = ['required', 'array'];
            $rules[$prefix][] = function (string $attribute, mixed $value, \Closure $fail) use ($field): void {
                $this->validateBlocksPayload($field, $attribute, $value, $fail);
            };
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesForTranslatableLocale(
        CollectionField $field,
        string $prefix,
        bool $required,
        ?int $excludeItemId,
    ): array {
        $presence = $required ? 'required' : 'nullable';
        $extraRules = $this->extraRulesForField($field, $prefix, $excludeItemId);

        return match ($field->type) {
            FieldTypeEnum::Tag,
            FieldTypeEnum::Multiselect,
            FieldTypeEnum::CheckboxGroup,
            FieldTypeEnum::CheckboxGroupTree => [
                $prefix => array_merge([$presence, 'array'], $extraRules),
                $prefix.'.*' => ['string', 'max:1024'],
            ],
            FieldTypeEnum::Map => [
                $prefix => [$presence, 'array', $this->mapGeometryRule()],
            ],
            FieldTypeEnum::Number => [
                $prefix => array_merge([$presence, 'numeric'], $extraRules, $this->numericBoundsRules($field)),
            ],
            FieldTypeEnum::Slider => [
                $prefix => array_merge([$presence, 'numeric'], $this->sliderValueRules($field), $extraRules),
            ],
            FieldTypeEnum::Hash => [
                $prefix => ['nullable', 'string', 'max:128'],
            ],
            FieldTypeEnum::Boolean => [
                $prefix => array_merge([$presence, 'boolean'], $extraRules),
            ],
            FieldTypeEnum::String,
            FieldTypeEnum::Autocomplete,
            FieldTypeEnum::ApiAutocomplete,
            FieldTypeEnum::Textarea,
            FieldTypeEnum::Wysiwyg,
            FieldTypeEnum::Markdown,
            FieldTypeEnum::Code,
            FieldTypeEnum::Select,
            FieldTypeEnum::RadioGroup,
            FieldTypeEnum::Date,
            FieldTypeEnum::Color => [
                $prefix => array_merge(
                    [$presence],
                    $this->stringValueRules($field),
                    $this->optionInRules($field),
                    $extraRules,
                ),
            ],
            FieldTypeEnum::Image => $field->hasArrayStorage()
                ? [$prefix => [$presence, 'array'], $prefix.'.*' => ['integer', Rule::exists('files', 'id')]]
                : [$prefix => [$presence, 'integer', Rule::exists('files', 'id')]],
            FieldTypeEnum::Files => $field->hasArrayStorage()
                ? [$prefix => [$presence, 'array'], $prefix.'.*' => ['integer', Rule::exists('files', 'id')]]
                : [$prefix => [$presence, 'integer', Rule::exists('files', 'id')]],
            FieldTypeEnum::M2a => [
                $prefix => [$presence, 'array'],
                $prefix.'.*' => ['array'],
                $prefix.'.*.related_collection_id' => array_merge(
                    ['required', 'integer', Rule::exists('collections', 'id')],
                    $this->m2aAllowedCollectionRules($field),
                ),
                $prefix.'.*.related_item_id' => ['required', 'integer', Rule::exists('collections_items', 'id')],
            ],
            FieldTypeEnum::Blocks => [
                $prefix => [
                    $presence,
                    'array',
                    function (string $attribute, mixed $value, \Closure $fail) use ($field): void {
                        $this->validateBlocksPayload($field, $attribute, $value, $fail);
                    },
                ],
                $prefix.'.*' => ['array'],
                $prefix.'.*.id' => ['required', 'uuid'],
                $prefix.'.*.type' => ['required', 'string'],
                $prefix.'.*.data' => ['required', 'array'],
            ],
            FieldTypeEnum::ManyToOne => [
                $prefix => [$presence, 'integer', $this->relatedItemExistsRule($field)],
            ],
            FieldTypeEnum::OneToMany,
            FieldTypeEnum::ManyToMany => [
                $prefix => [$presence, 'array', $this->manyToManyArrayRule($field)],
            ],
        };
    }

    /**
     * @return list<string|ValidationRule>
     */
    private function nonTranslatableRules(
        CollectionField $field,
        bool $required,
        ?int $excludeItemId,
    ): array {
        $presence = $required ? 'required' : 'nullable';
        $extraRules = $this->extraRulesForField($field, 'data.'.$field->name, $excludeItemId);

        return match ($field->type) {
            FieldTypeEnum::String,
            FieldTypeEnum::Autocomplete,
            FieldTypeEnum::ApiAutocomplete,
            FieldTypeEnum::Textarea,
            FieldTypeEnum::Wysiwyg,
            FieldTypeEnum::Markdown,
            FieldTypeEnum::Code,
            FieldTypeEnum::Select,
            FieldTypeEnum::RadioGroup,
            FieldTypeEnum::Date,
            FieldTypeEnum::Color => array_merge(
                [$presence],
                $this->stringValueRules($field),
                $this->optionInRules($field),
                $extraRules,
            ),
            FieldTypeEnum::Number => array_merge([$presence, 'numeric'], $this->numericBoundsRules($field), $extraRules),
            FieldTypeEnum::Slider => array_merge([$presence, 'numeric'], $this->sliderValueRules($field), $extraRules),
            FieldTypeEnum::Hash => ['nullable', 'string', 'max:128'],
            FieldTypeEnum::Boolean => array_merge([$presence, 'boolean'], $extraRules),
            FieldTypeEnum::Multiselect,
            FieldTypeEnum::CheckboxGroup,
            FieldTypeEnum::CheckboxGroupTree,
            FieldTypeEnum::Tag => array_merge([$presence, 'array'], $extraRules),
            FieldTypeEnum::Map => [$presence, 'array', $this->mapGeometryRule()],
            FieldTypeEnum::Image => $field->hasArrayStorage()
                ? [$presence, 'array']
                : [$presence, 'integer', Rule::exists('files', 'id')],
            FieldTypeEnum::Files => $field->hasArrayStorage()
                ? [$presence, 'array']
                : [$presence, 'integer', Rule::exists('files', 'id')],
            FieldTypeEnum::M2a => [$presence, 'array'],
            FieldTypeEnum::Blocks => [
                $presence,
                'array',
                function (string $attribute, mixed $value, \Closure $fail) use ($field): void {
                    $this->validateBlocksPayload($field, $attribute, $value, $fail);
                },
            ],
            FieldTypeEnum::ManyToOne => [$presence, 'integer', $this->relatedItemExistsRule($field)],
            FieldTypeEnum::OneToMany => [$presence, 'array'],
            FieldTypeEnum::ManyToMany => [$presence, 'array', $this->manyToManyArrayRule($field)],
        };
    }

    /**
     * Accept legacy `{ lat, lng }` or GeoJSON Point / MultiPoint.
     */
    private function mapGeometryRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_array($value)) {
                $fail('The '.$attribute.' must be a map geometry object.');

                return;
            }

            // Empty form submission (all blanks) — treat as null via normalizer.
            $isLegacyEmpty = (array_key_exists('lat', $value) || array_key_exists('lng', $value))
                && ($value['lat'] ?? '') === ''
                && ($value['lng'] ?? '') === '';
            $isGeoEmpty = isset($value['type'])
                && (! isset($value['coordinates']) || $value['coordinates'] === [] || $value['coordinates'] === null);

            if ($isLegacyEmpty || $isGeoEmpty) {
                return;
            }

            if (MapGeometryService::normalize($value) === null) {
                $fail('The '.$attribute.' must be GeoJSON Point/MultiPoint or {lat,lng}.');
            }
        };
    }

    /**
     * Accept bare ints or `{ related_item_id, meta }` objects for M2M links.
     */
    private function manyToManyArrayRule(CollectionField $field): \Closure
    {
        $exists = $this->relatedItemExistsRule($field);

        return function (string $attribute, mixed $value, \Closure $fail) use ($exists): void {
            if (! is_array($value)) {
                $fail('The '.$attribute.' must be an array.');

                return;
            }

            foreach ($value as $index => $entry) {
                if (is_numeric($entry)) {
                    $validator = validator(['id' => (int) $entry], ['id' => ['integer', $exists]]);
                    if ($validator->fails()) {
                        $fail('The '.$attribute.'.'.$index.' is invalid.');
                    }

                    continue;
                }

                if (! is_array($entry) || ! isset($entry['related_item_id'])) {
                    $fail('The '.$attribute.'.'.$index.' must be an integer or {related_item_id, meta}.');

                    continue;
                }

                $validator = validator(
                    ['id' => $entry['related_item_id'], 'meta' => $entry['meta'] ?? []],
                    ['id' => ['integer', $exists], 'meta' => ['sometimes', 'array']],
                );
                if ($validator->fails()) {
                    $fail('The '.$attribute.'.'.$index.' is invalid.');
                }
            }
        };
    }

    /**
     * @return list<string>
     */
    private function sliderValueRules(CollectionField $field): array
    {
        $min = data_get($field->settings, 'min', 0);
        $max = data_get($field->settings, 'max', 100);

        $rules = [];

        if (is_numeric($min)) {
            $rules[] = 'min:'.$min;
        }

        if (is_numeric($max)) {
            $rules[] = 'max:'.$max;
        }

        return $rules;
    }

    /**
     * @return list<string>
     */
    private function stringValueRules(CollectionField $field): array
    {
        $inputType = (string) data_get($field->settings, 'input_type', 'string');
        $maxLength = data_get($field->settings, 'max_length');

        $rules = match ($inputType) {
            'integer', 'bigInteger' => ['integer'],
            'float', 'decimal' => ['numeric'],
            'uuid' => ['uuid'],
            default => ['string'],
        };

        if (is_numeric($maxLength) && (int) $maxLength > 0) {
            $rules[] = 'max:'.(int) $maxLength;
        } elseif (in_array('string', $rules, true)) {
            $rules[] = 'max:'.$this->defaultStringMax($field);
        }

        return $rules;
    }

    private function defaultStringMax(CollectionField $field): int
    {
        return match ($field->type) {
            FieldTypeEnum::Textarea => StringLimitsService::CMS_TEXTAREA,
            FieldTypeEnum::Markdown => StringLimitsService::CMS_MARKDOWN,
            FieldTypeEnum::Code => StringLimitsService::CMS_CODE,
            FieldTypeEnum::Wysiwyg => StringLimitsService::CMS_WYSIWYG,
            default => StringLimitsService::CMS_STRING,
        };
    }

    /**
     * @return list<string>
     */
    private function numericBoundsRules(CollectionField $field): array
    {
        $rules = [];
        $min = data_get($field->settings, 'min');
        $max = data_get($field->settings, 'max');

        if (is_numeric($min)) {
            $rules[] = 'min:'.$min;
        }

        if (is_numeric($max)) {
            $rules[] = 'max:'.$max;
        }

        return $rules;
    }

    /**
     * When tag allow_other is explicitly off, values must be in presets.
     *
     * @return list<In>
     */
    private function tagPresetInRules(CollectionField $field): array
    {
        if ($field->type !== FieldTypeEnum::Tag) {
            return [];
        }

        // Default allow_other=true (FE parseTagFieldSettings); only gate when explicitly false.
        if (! array_key_exists('allow_other', $field->settings ?? [])
            || CollectionField::settingsFlagIsEnabled(data_get($field->settings, 'allow_other'))) {
            return [];
        }

        $presetsRaw = data_get($field->settings, 'presets', []);
        $presets = [];
        if (is_array($presetsRaw)) {
            foreach ($presetsRaw as $entry) {
                $value = trim((string) $entry);
                if ($value !== '') {
                    $presets[] = $value;
                }
            }
        } elseif (is_string($presetsRaw)) {
            foreach (explode(',', $presetsRaw) as $entry) {
                $value = trim($entry);
                if ($value !== '') {
                    $presets[] = $value;
                }
            }
        }

        if ($presets === []) {
            return [];
        }

        return [Rule::in($presets)];
    }

    /**
     * @return list<In>
     */
    private function m2aAllowedCollectionRules(CollectionField $field): array
    {
        $allowed = data_get($field->settings, 'allowed_collection_ids', []);
        if (! is_array($allowed) || $allowed === []) {
            return [];
        }

        $ids = array_values(array_filter(array_map('intval', $allowed), fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }

        return [Rule::in($ids)];
    }

    /**
     * When allow_duplicates is off, reject repeated relation/m2a entries.
     *
     * @param  'ids'|'m2m'|'m2a'  $shape
     */
    private function rejectDuplicateEntriesRule(CollectionField $field, string $shape): ?\Closure
    {
        if (CollectionField::settingsFlagIsEnabled(data_get($field->settings, 'allow_duplicates'))) {
            return null;
        }

        return function (string $attribute, mixed $value, \Closure $fail) use ($shape): void {
            if (! is_array($value)) {
                return;
            }

            $keys = [];
            foreach ($value as $entry) {
                $key = match ($shape) {
                    'ids' => is_numeric($entry) ? (string) (int) $entry : null,
                    'm2m' => is_numeric($entry)
                        ? (string) (int) $entry
                        : (is_array($entry) && isset($entry['related_item_id'])
                            ? (string) (int) $entry['related_item_id']
                            : null),
                    'm2a' => is_array($entry) && isset($entry['related_collection_id'], $entry['related_item_id'])
                        ? ((int) $entry['related_collection_id']).':'.((int) $entry['related_item_id'])
                        : null,
                    default => null,
                };

                if ($key === null) {
                    continue;
                }

                if (isset($keys[$key])) {
                    $fail(__('The :attribute field may not contain duplicates.', ['attribute' => $attribute]));

                    return;
                }

                $keys[$key] = true;
            }
        };
    }

    /**
     * @return list<In|string>
     */
    private function optionInRules(CollectionField $field): array
    {
        if (! in_array($field->type, [
            FieldTypeEnum::Select,
            FieldTypeEnum::RadioGroup,
            FieldTypeEnum::Autocomplete,
            FieldTypeEnum::Multiselect,
            FieldTypeEnum::CheckboxGroup,
        ], true)) {
            return [];
        }

        if (CollectionField::settingsFlagIsEnabled(data_get($field->settings, 'allow_other', false))) {
            return [];
        }

        $options = data_get($field->settings, 'options', []);
        if (! is_array($options)) {
            return [];
        }

        $values = [];
        foreach ($options as $option) {
            if (is_array($option) && isset($option['value']) && (string) $option['value'] !== '') {
                $values[] = (string) $option['value'];
            }
        }

        if ($values === []) {
            return [];
        }

        return [Rule::in($values)];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fieldIsEffectivelyRequired(CollectionField $field, array $data): bool
    {
        if (! $this->isEnforcingRequired) {
            return false;
        }

        $flags = $this->conditionEvaluator->effectiveFlags($field, $data);

        if ($flags['hidden']) {
            return false;
        }

        return $flags['required'];
    }

    /**
     * Static required from settings / validation_rules only (ignores conditions).
     */
    private function fieldIsStaticallyRequired(CollectionField $field): bool
    {
        if ($field->isRequired()) {
            return true;
        }

        $rawRules = data_get($field->settings, 'validation_rules', []);
        if (! is_array($rawRules)) {
            return false;
        }

        foreach ($rawRules as $rule) {
            if (is_array($rule) && ($rule['operator'] ?? null) === 'required') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function presenceRule(CollectionField $field, bool $creating, array $data): mixed
    {
        if (! $this->isEnforcingRequired) {
            return $creating ? 'nullable' : 'sometimes';
        }

        if ($this->fieldIsStaticallyRequired($field)) {
            $flags = $this->conditionEvaluator->effectiveFlags($field, $data);
            if ($flags['hidden']) {
                return $creating ? 'nullable' : 'sometimes';
            }

            return 'required';
        }

        $conditions = data_get($field->settings, 'conditions');
        if (is_array($conditions) && array_key_exists('required', $conditions)) {
            return Rule::requiredIf(function () use ($field): bool {
                $payload = request()->input('data', []);
                if (! is_array($payload)) {
                    $payload = [];
                }

                $flags = $this->conditionEvaluator->effectiveFlags($field, $payload);

                return $flags['required'] && ! $flags['hidden'];
            });
        }

        return $creating ? 'nullable' : 'sometimes';
    }

    private function relatedItemExistsRule(CollectionField $field): Exists
    {
        $relatedCollectionId = data_get($field->settings, 'related_collection_id');

        return Rule::exists('collections_items', 'id')->where(
            fn ($query) => $query->where('collection_id', (int) $relatedCollectionId)
        );
    }

    /**
     * @return list<string>
     */
    private function allowedLocales(): array
    {
        return $this->localeResolver->allowedLocales();
    }

    /**
     * Check if a value is non-empty for translatable field validation.
     */
    private function hasNonEmptyValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }

        if (is_array($value) && count($value) === 0) {
            return false;
        }

        if (is_string($value) && trim($value) === '') {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assertKnownKeysOnly(Collection $collection, array $data): void
    {
        $collection->loadMissing('fields');
        $allowed = $collection->fields->pluck('name')->all();

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                abort(422, __('Unknown field :key.', ['key' => $key]));
            }
        }
    }

    private function validateBlocksPayload(CollectionField $field, string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        $types = $this->blocksFieldSchema->blockTypeMap($field);

        foreach ($value as $index => $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $schema = $types[$type] ?? null;
            if (! is_array($schema)) {
                $fail(__(':attribute block type is invalid.', ['attribute' => $attribute.'.'.$index]));

                continue;
            }

            $blockData = is_array($block['data'] ?? null) ? $block['data'] : [];
            $nestedRules = [];

            foreach ($schema['fields'] as $definition) {
                $nestedField = $this->blocksFieldSchema->toFieldDefinition($definition);
                $flags = $this->conditionEvaluator->effectiveFlags($nestedField, $blockData);

                // Hidden-by-condition nested fields are not required (aligned with top-level).
                if ($flags['hidden']) {
                    continue;
                }

                $nestedPrefix = 'data.'.$nestedField->name;
                $required = $this->isEnforcingRequired && $flags['required'];

                if ($nestedField->translatable) {
                    $nestedRules = array_merge(
                        $nestedRules,
                        $this->rulesForTranslatableLocaleMap($nestedField, $nestedPrefix)
                    );

                    continue;
                }

                $nestedRules[$nestedPrefix] = $this->nonTranslatableRules($nestedField, $required, null);
            }

            $validator = Validator::make(['data' => $blockData], $nestedRules);
            if ($validator->fails()) {
                foreach ($validator->errors()->all() as $message) {
                    $fail($message);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesForTranslatableLocaleMap(CollectionField $field, string $prefix): array
    {
        $allowedLocales = $this->allowedLocales();
        $rules = [
            $prefix => [
                'nullable',
                'array',
                function (string $attribute, mixed $value, \Closure $fail) use ($allowedLocales): void {
                    if (! is_array($value)) {
                        return;
                    }

                    foreach (array_keys($value) as $locale) {
                        if (! is_string($locale) || ! in_array($locale, $allowedLocales, true)) {
                            $fail(__('Locale :locale is not enabled.', ['locale' => (string) $locale]));
                        }
                    }
                },
            ],
        ];

        foreach ($allowedLocales as $locale) {
            $rules = array_merge(
                $rules,
                $this->rulesForTranslatableLocale($field, $prefix.'.'.$locale, false, null)
            );
        }

        return $rules;
    }

    /**
     * Rules from the field's `validation_rules` settings, minus `required` on a {@see withoutRequiredRules()} copy.
     *
     * @return list<string|ValidationRule>
     */
    private function extraRulesForField(CollectionField $field, string $prefix, ?int $excludeItemId): array
    {
        $extraRules = $this->validationRuleEvaluator->rulesForField($field, $prefix, $excludeItemId);
        if ($this->isEnforcingRequired) {
            return $extraRules;
        }

        return array_values(array_filter(
            $extraRules,
            static fn (mixed $rule): bool => $rule !== 'required',
        ));
    }
}
