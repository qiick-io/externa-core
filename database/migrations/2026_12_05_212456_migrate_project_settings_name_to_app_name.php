<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Copy project General display name from legacy settings key `name` to fleet `app_name`.
 *
 * Existing `name` rows stay in place for older readers; dual-write on save keeps them aligned.
 */
return new class extends Migration
{
    public function up(): void
    {
        $nameRows = DB::table('settings')
            ->where('scope', 'project')
            ->where('group', 'project')
            ->where('key', 'name')
            ->get();

        foreach ($nameRows as $nameRow) {
            $exists = DB::table('settings')
                ->where('scope', $nameRow->scope)
                ->where('group', $nameRow->group)
                ->where('key', 'app_name')
                ->when(
                    property_exists($nameRow, 'scope_ref'),
                    fn ($query) => $query->where('scope_ref', $nameRow->scope_ref),
                    fn ($query) => $query->where('scope_id', $nameRow->scope_id),
                )
                ->exists();

            if ($exists) {
                continue;
            }

            $attributes = [
                'scope' => $nameRow->scope,
                'group' => $nameRow->group,
                'key' => 'app_name',
                'value' => $nameRow->value,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (property_exists($nameRow, 'scope_ref')) {
                $attributes['scope_ref'] = $nameRow->scope_ref;
            }

            if (property_exists($nameRow, 'scope_id')) {
                $attributes['scope_id'] = $nameRow->scope_id;
            }

            DB::table('settings')->insert($attributes);
        }
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('scope', 'project')
            ->where('group', 'project')
            ->where('key', 'app_name')
            ->delete();
    }
};
