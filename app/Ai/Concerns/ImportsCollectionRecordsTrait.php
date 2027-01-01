<?php

namespace App\Ai\Concerns;

use App\Actions\Collections\CreateCollectionItemAction;
use App\Actions\Collections\UpdateCollectionItemAction;
use App\Data\Collections\CollectionItemWriteData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\PolicyRequestResolverService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Search\MeilisearchSyncDispatcherService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared helpers for AI tools that create collections/fields and import item rows.
 * Expects LogsAiToolUseTrait (for logAiMutation).
 */
trait ImportsCollectionRecordsTrait
{
    /** Set by ImportCollectionJob, which already runs off the request; never a model argument. */
    private bool $isSyncForced = false;

    /** Run the import in this process instead of queueing it again. */
    public function withSyncForced(): static
    {
        $this->isSyncForced = true;

        return $this;
    }

    /**
     * @return array{0: Collection, 1: bool}|string
     */
    private function resolveCollectionForImport(int $collectionId, string $collectionName): array|string
    {
        if ($collectionId > 0) {
            $collection = Collection::query()->with('fields')->find($collectionId);

            if ($collection === null) {
                return 'Error: Collection not found.';
            }

            return [$collection, false];
        }

        if ($collectionName === '') {
            return 'Error: collection_id or collection_name is required.';
        }

        $slug = Str::slug($collectionName);

        $existing = Collection::query()
            ->with('fields')
            ->where(function ($query) use ($collectionName, $slug): void {
                $query->where('name', $collectionName)->orWhere('slug', $slug);
            })
            ->first();

        if ($existing !== null) {
            return [$existing, false];
        }

        $collection = Collection::query()->create([
            'name' => $collectionName,
            'slug' => Str::slug($collectionName),
            'is_singleton' => false,
        ]);

        $this->logAiMutation($collection, 'create_collection');
        $collection->load('fields');

        return [$collection, true];
    }

    /**
     * Why the signed-in user may not import these rows into an existing collection, or null.
     * New columns change the field definitions and an upsert changes stored items, so both need the
     * global edit permission and Update. Rows alone need Read and Create.
     *
     * @param  list<array<string, string>>  $rows
     */
    protected function importDenial(Collection $collection, array $rows, string $upsertKey = ''): ?string
    {
        $user = auth()->user();
        $request = app(PolicyRequestResolverService::class)->forUser($user instanceof User ? $user : null);
        $permissions = app(CollectionPermissionEnforcerService::class);

        if (! $permissions->allowsWithinCollectionGrants($request, $collection, CollectionPermissionActionEnum::Read)) {
            return 'Error: Collection not found.';
        }

        $headers = $this->importHeaders($rows);
        $hasNewFields = array_filter($headers, fn (string $header): bool => ! $this->headerMatchesExistingField($header, $collection)) !== [];
        // An upsert reads the stored items; without that it would only add duplicates.
        $isAllowed = ($upsertKey === '' || ($permissions->hasGlobalPermission($request, PermissionEnum::CanShowCollections)
                && $permissions->isCollectionReadable($request, $collection)))
            && $permissions->allowsWithinCollectionGrants($request, $collection, CollectionPermissionActionEnum::Create)
            && (($upsertKey === '' && ! $hasNewFields)
                || $permissions->canExtendCollection($request, $collection));

        return $isAllowed ? null : 'Error: This action is unauthorized for the collection.';
    }

    /**
     * Prepare the complete schema before importing records so a rejected field rolls back all schema changes.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{Collection, bool, list<string>}|string
     */
    protected function prepareCollectionImport(int $collectionId, string $collectionName, array $rows, string $upsertKey): array|string
    {
        return DB::transaction(function () use ($collectionId, $collectionName, $rows, $upsertKey): array|string {
            $resolved = $this->resolveCollectionForImport($collectionId, $collectionName);

            if (is_string($resolved)) {
                return $resolved;
            }

            [$collection, $isCreated] = $resolved;

            if (! $isCreated && ($error = $this->importDenial($collection, $rows, $upsertKey))) {
                return $error;
            }

            return [$collection, $isCreated, $this->ensureFieldsFromHeaders($collection, $this->importHeaders($rows), $rows)];
        });
    }

    /**
     * @param  list<string|null>  $headerRow
     * @param  list<array<string, string>>  $sampleRows
     * @return list<string> created field names
     */
    protected function ensureFieldsFromHeaders(Collection $collection, array $headerRow, array $sampleRows = []): array
    {
        $created = [];
        $usedNames = $collection->fields->pluck('name')->map(fn ($name) => strtolower((string) $name))->all();
        $usedNames = array_fill_keys($usedNames, true);

        foreach ($headerRow as $header) {
            $label = trim((string) $header);

            if ($label === '') {
                continue;
            }

            if ($this->headerMatchesExistingField($label, $collection)) {
                continue;
            }

            $fieldName = $this->uniqueFieldNameFromHeader($label, $usedNames);

            if ($fieldName === null) {
                continue;
            }

            [$fieldType, $settings] = $this->inferFieldDefinition($label, $sampleRows);

            /** @var CollectionField $field */
            $field = $collection->fields()->create([
                'name' => $fieldName,
                'type' => $fieldType,
                'translatable' => false,
                'settings' => $settings,
            ]);

            $this->logAiMutation($field, 'create_field');
            $usedNames[strtolower($fieldName)] = true;
            $created[] = $fieldName;
        }

        return $created;
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<string>
     */
    private function importHeaders(array $rows): array
    {
        $headers = [];

        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $label = trim((string) $key);

                if ($label !== '') {
                    $headers[$label] = $label;
                }
            }
        }

        return array_values($headers);
    }

    /**
     * Import rows already keyed by source labels (CSV headers or JSON keys).
     *
     * @param  list<array<string, string>>  $rows
     * @param  Request|null  $enforcedFor  Whose field and item rules each row must respect. Null for a
     *                                     signed webhook and for a collection this import just created.
     * @param  list<string>|null  $fieldsCreated
     * @return array{
     *     mapped_headers: list<string>,
     *     fields_created: list<string>,
     *     created: int,
     *     updated: int,
     *     skipped: int,
     *     errors: list<string>
     * }
     */
    protected function importAssociativeRows(
        Collection $collection,
        array $rows,
        int $maxRows,
        string $upsertKey = '',
        ?Request $enforcedFor = null,
        ?array $fieldsCreated = null,
    ): array {
        $headerList = $this->importHeaders($rows);
        $fieldsCreated ??= DB::transaction(fn (): array => $this->ensureFieldsFromHeaders($collection, $headerList, $rows));
        $collection->load('fields');

        $labelToField = $this->mapLabelsToFields($headerList, $collection);

        if ($labelToField === []) {
            $permissions = app(CollectionPermissionEnforcerService::class);
            $fieldNames = $collection->fields->pluck('name')->filter(
                fn (string $name): bool => $enforcedFor === null || $permissions->isFieldReadable($enforcedFor, $collection, $name),
            );

            throw new \RuntimeException(
                'No columns match the collection fields ('.
                $fieldNames->implode(', ').
                ')'
            );
        }

        $assembler = app(CollectionItemValuesAssemblerService::class);
        $createAction = app(CreateCollectionItemAction::class);
        $updateAction = app(UpdateCollectionItemAction::class);

        // ponytail: suppress per-row webhooks + Meilisearch on bulk import (ceiling: no summary event; upgrade: batched webhook / reindex)
        return OutboundWebhookDispatcherService::withoutWebhooks(function () use (
            $collection,
            $rows,
            $maxRows,
            $upsertKey,
            $labelToField,
            $fieldsCreated,
            $assembler,
            $createAction,
            $updateAction,
            $enforcedFor,
        ): array {
            return MeilisearchSyncDispatcherService::withoutMeilisearch(function () use (
                $collection,
                $rows,
                $maxRows,
                $upsertKey,
                $labelToField,
                $fieldsCreated,
                $assembler,
                $createAction,
                $updateAction,
                $enforcedFor,
            ): array {
                $created = 0;
                $updated = 0;
                $skipped = 0;
                /** @var list<string> $errors */
                $errors = [];
                $rowNumber = 0;
                $upsertFieldName = $upsertKey === '' ? null : ($labelToField[$upsertKey] ?? $upsertKey);
                $existingByUpsertValue = [];

                $permissions = app(CollectionPermissionEnforcerService::class);

                // A key the person cannot read gets the same answer as one that does not exist.
                if ($upsertFieldName !== null && (! $collection->fields->contains('name', $upsertFieldName)
                    || ($enforcedFor !== null && ! $permissions->isFieldReadable($enforcedFor, $collection, $upsertFieldName)))) {
                    throw new \RuntimeException("upsert_key field not found: {$upsertKey}");
                }

                if ($upsertFieldName !== null) {
                    $candidates = CollectionItem::query()->where('collection_id', $collection->id);

                    if ($enforcedFor !== null) {
                        $permissions->constrainReadableItems($enforcedFor, $collection, $candidates);
                    }

                    foreach ($candidates->get() as $existingItem) {
                        // An item outside the filters is no match, so its row is created like any other.
                        if ($enforcedFor !== null && $permissions->itemWriteDenialMessage($enforcedFor, $collection, $existingItem) !== null) {
                            continue;
                        }

                        $existingValue = $assembler->assemble($existingItem)[$upsertFieldName] ?? null;

                        if (is_scalar($existingValue) && (string) $existingValue !== '') {
                            $existingByUpsertValue[(string) $existingValue] = $existingItem;
                        }
                    }
                }

                foreach ($rows as $row) {
                    $rowNumber++;

                    if ($created + $updated + $skipped >= $maxRows) {
                        $errors[] = 'Interrotto dopo '.$maxRows.' righe (limite massimo).';
                        break;
                    }

                    if ($this->associativeRowIsEmpty($row)) {
                        $skipped++;

                        continue;
                    }

                    if ($collection->is_singleton && $collection->items()->exists()) {
                        $skipped++;
                        $errors[] = "Row {$rowNumber}: singleton collection already has an item.";

                        continue;
                    }

                    $data = [];

                    foreach ($labelToField as $label => $fieldName) {
                        $data[$fieldName] = isset($row[$label]) ? trim((string) $row[$label]) : '';
                    }

                    try {
                        $upsertValue = $upsertFieldName === null ? null : ($data[$upsertFieldName] ?? null);
                        $item = is_scalar($upsertValue) && (string) $upsertValue !== ''
                            ? ($existingByUpsertValue[(string) $upsertValue] ?? null)
                            : null;
                        $isUpdate = $item !== null;

                        if ($enforcedFor !== null) {
                            $permissions->assertWritableFields($enforcedFor, $collection, $data, $isUpdate ? 'update' : 'create');
                        }

                        if ($isUpdate) {
                            $data = array_replace($assembler->assemble($item), $data);
                            // ponytail: bulk import skips RuleBuilder (inferred/remote rows often fail type/required); Action still owns normalize+persist. Ceiling: bad rows land; upgrade: per-field coerce + validate.
                            $item = $updateAction->execute(new CollectionItemWriteData(
                                collection: $collection,
                                data: $data,
                                item: $item,
                                creating: false,
                                version: $collection->versioning ? 'draft' : 'published',
                                shouldValidate: false,
                                shouldMergeIncoming: false,
                                shouldEnforceVersioningGuard: false,
                            ));
                            $updated++;
                        } else {
                            $item = $createAction->execute(new CollectionItemWriteData(
                                collection: $collection,
                                data: $data,
                                creating: true,
                                shouldValidate: false,
                            ));
                            $created++;
                            $this->logAiMutation($item, 'import_create_item');

                            if (is_scalar($upsertValue) && (string) $upsertValue !== '') {
                                $existingByUpsertValue[(string) $upsertValue] = $item;
                            }
                        }
                    } catch (Throwable $exception) {
                        $skipped++;
                        $errors[] = "Row {$rowNumber}: ".$exception->getMessage();
                    }
                }

                return [
                    'mapped_headers' => array_values(array_unique(array_values($labelToField))),
                    'fields_created' => $fieldsCreated,
                    'created' => $created,
                    'updated' => $updated,
                    'skipped' => $skipped,
                    'errors' => array_slice($errors, 0, 25),
                ];
            });
        });
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return array<string, mixed>
     */
    protected function previewAssociativeRows(?Collection $collection, array $rows, int $previewRows = 10): array
    {
        $headers = array_values(array_unique(array_merge(...array_map('array_keys', $rows))));
        $proposedFields = [];
        $usedNames = $collection?->fields
            ->pluck('name')
            ->map(fn ($name): string => strtolower((string) $name))
            ->mapWithKeys(fn (string $name): array => [$name => true])
            ->all() ?? [];

        foreach ($headers as $header) {
            if ($collection !== null && $this->headerMatchesExistingField($header, $collection)) {
                continue;
            }

            $fieldName = $this->uniqueFieldNameFromHeader($header, $usedNames);

            if ($fieldName === null) {
                continue;
            }

            [$type, $settings] = $this->inferFieldDefinition($header, $rows);
            $proposedFields[] = [
                'name' => $fieldName,
                'type' => $type->value,
                'settings' => $settings,
            ];
            $usedNames[strtolower($fieldName)] = true;
        }

        return [
            'dry_run' => true,
            'collection_id' => $collection?->id,
            'collection_name' => $collection?->name,
            'proposed_fields' => $proposedFields,
            'rows_found' => count($rows),
            'preview_rows' => array_slice($rows, 0, $previewRows),
        ];
    }

    /**
     * @param  list<array<string, string>>  $sampleRows
     * @return array{0: FieldTypeEnum, 1: array<string, mixed>|null}
     */
    protected function inferFieldDefinition(string $label, array $sampleRows): array
    {
        $values = array_values(array_filter(
            array_map(fn (array $row): string => trim((string) ($row[$label] ?? '')), $sampleRows),
            fn (string $value): bool => $value !== '',
        ));

        if ($values === []) {
            return [FieldTypeEnum::String, null];
        }

        $lowerValues = array_map('strtolower', $values);
        $booleanValues = ['true', 'false', 'yes', 'no', 'on', 'off', '1', '0'];

        if (array_diff($lowerValues, $booleanValues) === []) {
            return [FieldTypeEnum::Boolean, null];
        }

        if (array_filter($values, 'is_numeric') === $values) {
            return [FieldTypeEnum::Number, null];
        }

        if (array_filter($values, fn (string $value): bool => (bool) preg_match(
            '/^\d{4}-\d{2}-\d{2}(?:[T ][0-9:.+-Z]+)?$|^\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4}$/',
            $value,
        )) === $values) {
            return [FieldTypeEnum::Date, null];
        }

        $uniqueValues = array_values(array_unique($values));

        if (
            count($values) >= 3
            && count($uniqueValues) >= 2
            && count($uniqueValues) <= 10
            && count($uniqueValues) <= floor(count($values) * 0.75)
        ) {
            return [
                FieldTypeEnum::Select,
                ['options' => array_map(
                    fn (string $value): array => ['value' => $value, 'label' => $value],
                    $uniqueValues,
                )],
            ];
        }

        return [FieldTypeEnum::String, null];
    }

    protected function headerMatchesExistingField(string $label, Collection $collection): bool
    {
        $candidates = $this->headerCandidates($label);

        foreach ($collection->fields as $field) {
            /** @var CollectionField $field */
            $fieldKeys = [
                strtolower($field->name),
                Str::slug($field->name),
            ];

            foreach ($candidates as $candidate) {
                if (in_array($candidate, $fieldKeys, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, bool>  $usedNames  Names already taken, as keys.
     */
    protected function uniqueFieldNameFromHeader(string $label, array &$usedNames): ?string
    {
        $base = Str::slug($label, '_');

        if ($base === '') {
            return null;
        }

        if (! preg_match('/^[a-z]/', $base)) {
            $base = 'f_'.$base;
        }

        $base = preg_replace('/[^a-z0-9_]/', '', $base) ?? $base;

        if ($base === '' || ! preg_match('/^[a-z][a-z0-9_]*$/', $base)) {
            return null;
        }

        $candidate = $base;
        $suffix = 2;

        while (isset($usedNames[strtolower($candidate)])) {
            $candidate = $base.'_'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param  list<string|null>  $headerRow
     * @return array<int, string> column index => field name
     */
    protected function mapHeadersToFields(array $headerRow, Collection $collection): array
    {
        $labelToField = $this->mapLabelsToFields(
            array_map(fn ($header) => trim((string) $header), $headerRow),
            $collection,
        );

        $mapped = [];

        foreach ($headerRow as $index => $header) {
            $label = trim((string) $header);

            if ($label !== '' && isset($labelToField[$label])) {
                $mapped[(int) $index] = $labelToField[$label];
            }
        }

        return $mapped;
    }

    /**
     * @param  list<string|null>  $labels
     * @return array<string, string> label => field name
     */
    protected function mapLabelsToFields(array $labels, Collection $collection): array
    {
        /** @var array<string, string> $fieldByKey */
        $fieldByKey = [];

        foreach ($collection->fields as $field) {
            /** @var CollectionField $field */
            $fieldByKey[strtolower($field->name)] = $field->name;
            $fieldByKey[Str::slug($field->name)] = $field->name;
            $fieldByKey[Str::slug($field->name, '_')] = $field->name;
        }

        $mapped = [];

        foreach ($labels as $label) {
            $trimmed = trim((string) $label);

            if ($trimmed === '' || isset($mapped[$trimmed])) {
                continue;
            }

            foreach ($this->headerCandidates($trimmed) as $candidate) {
                if (isset($fieldByKey[$candidate])) {
                    $mapped[$trimmed] = $fieldByKey[$candidate];
                    break;
                }
            }
        }

        return $mapped;
    }

    /**
     * @return list<string>
     */
    protected function headerCandidates(string $label): array
    {
        $slugUnderscore = Str::slug($label, '_');
        $prefixed = preg_match('/^[a-z]/', $slugUnderscore) ? $slugUnderscore : 'f_'.$slugUnderscore;

        return array_values(array_unique(array_filter([
            strtolower($label),
            Str::slug($label),
            $slugUnderscore,
            strtolower(str_replace(' ', '_', $label)),
            $prefixed,
        ])));
    }

    /**
     * @param  list<string|null>  $row
     */
    protected function rowIsEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string>  $row
     */
    protected function associativeRowIsEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
