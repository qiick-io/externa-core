<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Supplies live candidate relations with collection and tenant identity in each row. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (array_keys($this->views()) as $name) {
            DB::statement("DROP VIEW IF EXISTS {$name}");
        }

        foreach (array_reverse($this->views(), preserve_keys: true) as $name => $query) {
            DB::statement("CREATE VIEW {$name} AS {$query}");
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->views()) as $name) {
            DB::statement("DROP VIEW IF EXISTS {$name}");
        }
    }

    /** @return array<string, string> */
    private function views(): array
    {
        return [
            'access_collection_item_fields' => 'SELECT items.id, items.collection_public_id, items.collection_slug, items.organisation_id, fields.name AS field_name'
                .' FROM access_collection_items AS items JOIN collections_fields AS fields ON fields.collection_id = items.collection_id',
            'access_collection_item_scope' => 'SELECT items.id, collections.public_id AS collection_public_id, collections.organisation_id'
                .' FROM collections LEFT JOIN collections_items AS items ON items.collection_id = collections.id',
            'access_collection_items' => 'SELECT items.id, items.collection_id, collections.public_id AS collection_public_id, LOWER(collections.slug) AS collection_slug, collections.organisation_id'
                .' FROM collections_items AS items JOIN collections ON collections.id = items.collection_id'
                .' WHERE items.deleted_at IS NULL AND collections.deleted_at IS NULL',
            'access_collections' => 'SELECT id, public_id, LOWER(slug) AS collection_slug, organisation_id FROM collections WHERE deleted_at IS NULL',
            'access_files' => 'SELECT id, uuid, organisation_id, effective_access FROM files WHERE deleted_at IS NULL AND effective_access IS NOT NULL',
        ];
    }
};
