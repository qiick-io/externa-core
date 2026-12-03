<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use App\Models\CollectionItem;
use App\Services\Collections\CollectionItemDetailValuesService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Materializes the detail-side value facts from each original EAV row without changing it. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->pretending()) {
            return;
        }

        $projection = app(CollectionItemDetailValuesService::class);
        CollectionItem::query()->withTrashed()->with(['collection.fields', 'fieldValues'])->lazyById(250)
            ->each(fn (CollectionItem $item) => DB::transaction(fn () => $projection->sync($item)));
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the typed item facts available to the rollback evaluator.');
    }
};
