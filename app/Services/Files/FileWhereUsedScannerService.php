<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FieldTypeEnum;
use App\Models\CollectionField;
use App\Models\CollectionItemValue;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Collections\BlocksFieldSchemaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * On-demand scan of collection item values that reference a given file id.
 *
 * The prefilter runs in bounded pages until a reference index can replace the scan.
 * Every result, cached or per viewer, holds at most MAX_VISIBLE_REFERENCES references.
 */
class FileWhereUsedScannerService
{
    private const CACHE_SECONDS = 30;

    private const int CANDIDATE_PAGE_SIZE = 250;

    private const int MAX_VISIBLE_REFERENCES = 100;

    public function __construct(
        private BlocksFieldSchemaService $blocksFieldSchema,
        private CollectionPermissionEnforcerService $permissions,
    ) {}

    /**
     * @return list<array{
     *     collection_id: int,
     *     collection_name: string,
     *     collection_slug: string,
     *     item_id: int,
     *     field: string
     * }>
     */
    public function findReferences(int $fileId, ?Request $viewer = null): array
    {
        if ($fileId < 1) {
            return [];
        }

        if ($viewer !== null) {
            return $this->scan($fileId, $viewer);
        }

        return Cache::remember(
            "file-where-used:{$fileId}",
            self::CACHE_SECONDS,
            fn (): array => $this->scan($fileId),
        );
    }

    public function countReferences(int $fileId): int
    {
        return count($this->findReferences($fileId));
    }

    public function forget(int $fileId): void
    {
        Cache::forget("file-where-used:{$fileId}");
    }

    /**
     * @return list<array{
     *     collection_id: int,
     *     collection_name: string,
     *     collection_slug: string,
     *     item_id: int,
     *     field: string
     * }>
     */
    private function scan(int $fileId, ?Request $viewer = null): array
    {
        // A subquery keeps every eligible field out of the bindings.
        $fieldIds = CollectionField::query()
            ->whereIn('type', [
                FieldTypeEnum::Image->value,
                FieldTypeEnum::Files->value,
                FieldTypeEnum::Blocks->value,
            ])
            ->select('id');

        $needle = (string) $fileId;
        $driver = DB::connection()->getDriverName();

        $candidates = CollectionItemValue::query()
            ->whereIn('field_id', $fieldIds)
            ->whereHas('item', static fn ($q) => $q->whereNull('deleted_at'))
            ->where(function ($q) use ($needle, $driver): void {
                if ($driver === 'pgsql') {
                    // raw-sql: reviewed — needle bound; driver-specific CAST/LIKE literals only
                    $q->whereRaw('value::text LIKE ?', ['%'.$needle.'%']);
                } elseif ($driver === 'sqlite') {
                    // raw-sql: reviewed — needle bound; driver-specific CAST/LIKE literals only
                    $q->whereRaw('CAST(value AS TEXT) LIKE ?', ['%'.$needle.'%']);
                } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                    // raw-sql: reviewed — needle bound; driver-specific CAST/LIKE literals only
                    $q->whereRaw('CAST(JSON_UNQUOTE(value) AS CHAR) LIKE ?', ['%'.$needle.'%']);
                } else {
                    // raw-sql: reviewed — needle bound; driver-specific CAST/LIKE literals only
                    $q->whereRaw('CAST(value AS CHAR) LIKE ?', ['%'.$needle.'%']);
                }
            })
            ->with(['item.collection:id,public_id,organisation_id,name,slug', 'field:id,name,type,settings'])
            ->lazyById(self::CANDIDATE_PAGE_SIZE);

        $refs = [];
        $seen = [];

        foreach ($candidates as $row) {
            $field = $row->field;
            $item = $row->item;
            if ($field === null || $item === null || $item->collection === null) {
                continue;
            }

            if (! $this->valueReferencesFile($row->value, $field, $fileId)) {
                continue;
            }

            if ($viewer !== null
                && ($this->permissions->stripData($viewer, $item->collection, [$field->name => true]) === []
                    || ! $this->permissions->isItemReadable($viewer, $item->collection, $item))) {
                continue;
            }

            $key = $item->collection_id.'|'.$item->id.'|'.$field->name;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $refs[] = [
                'collection_id' => (int) $item->collection_id,
                'collection_name' => (string) $item->collection->name,
                'collection_slug' => (string) $item->collection->slug,
                'item_id' => (int) $item->id,
                'field' => (string) $field->name,
            ];

            if (count($refs) >= self::MAX_VISIBLE_REFERENCES) {
                break;
            }
        }

        usort(
            $refs,
            static fn (array $a, array $b): int => [$a['collection_name'], $a['item_id'], $a['field']]
                <=> [$b['collection_name'], $b['item_id'], $b['field']],
        );

        return $refs;
    }

    private function valueReferencesFile(mixed $value, CollectionField $field, int $fileId): bool
    {
        $type = $field->type instanceof FieldTypeEnum
            ? $field->type
            : FieldTypeEnum::tryFrom((string) $field->type);

        if ($type === null) {
            return false;
        }

        if ($type === FieldTypeEnum::Blocks) {
            return in_array($fileId, $this->collectBlockFileIds($value, $field), true);
        }

        // Array-storage fields (files / multi-image) store one id per value row.
        if ($field->hasArrayStorage()
            && in_array($type, [FieldTypeEnum::Files, FieldTypeEnum::Image], true)) {
            if (is_array($value)) {
                foreach ($value as $entry) {
                    if ($this->normalizeId($entry) === $fileId) {
                        return true;
                    }
                }

                return false;
            }

            return $this->normalizeId($value) === $fileId;
        }

        if (in_array($type, [FieldTypeEnum::Image, FieldTypeEnum::Files], true)) {
            return $this->normalizeId($value) === $fileId;
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private function collectBlockFileIds(mixed $rawBlocks, CollectionField $blocksField): array
    {
        if (! is_array($rawBlocks)) {
            return [];
        }

        $types = $this->blocksFieldSchema->blockTypeMap($blocksField);
        $ids = [];

        foreach ($rawBlocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $schema = $types[$type] ?? null;
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            if (! is_array($schema)) {
                continue;
            }

            foreach ($schema['fields'] as $definition) {
                $nestedType = FieldTypeEnum::tryFrom((string) ($definition['type'] ?? ''));
                $name = (string) ($definition['name'] ?? '');
                if ($nestedType === null || $name === '' || ! array_key_exists($name, $data)) {
                    continue;
                }

                $nestedValue = $data[$name];

                if ($nestedType === FieldTypeEnum::Blocks) {
                    $nestedField = $this->blocksFieldSchema->toFieldDefinition($definition);
                    foreach ($this->collectBlockFileIds($nestedValue, $nestedField) as $id) {
                        $ids[] = $id;
                    }

                    continue;
                }

                $values = ($definition['translatable'] ?? false) === true && is_array($nestedValue)
                    ? array_values($nestedValue)
                    : [$nestedValue];

                foreach ($values as $value) {
                    if ($nestedType === FieldTypeEnum::Files && is_array($value)) {
                        foreach ($value as $entry) {
                            $id = $this->normalizeId($entry);
                            if ($id !== null) {
                                $ids[] = $id;
                            }
                        }

                        continue;
                    }

                    if (! in_array($nestedType, [FieldTypeEnum::Image, FieldTypeEnum::Files], true)) {
                        continue;
                    }

                    $id = $this->normalizeId($value);
                    if ($id !== null) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function normalizeId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $id = (int) $value;

            return $id > 0 ? $id : null;
        }
        if (is_array($value) && isset($value['id']) && is_numeric($value['id'])) {
            $id = (int) $value['id'];

            return $id > 0 ? $id : null;
        }

        return null;
    }
}
