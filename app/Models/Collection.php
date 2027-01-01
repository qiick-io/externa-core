<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollectionStatusEnum;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Collections\CollectionSchemaLimitService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use App\Traits\HasResourceGrantSourceIdentityTrait;
use App\Traits\LogsApplicationActivityTrait;
use Carbon\CarbonImmutable;
use Database\Factories\CollectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\EloquentSortable\Sortable;
use Spatie\EloquentSortable\SortableTrait;
use Spatie\Permission\PermissionRegistrar;

/**
 * Content collection definition with ordered fields and items; supports singleton mode.
 *
 * @property-read int $id
 * @property string|null $public_id
 * @property string|null $organisation_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property CollectionStatusEnum $status
 * @property string|null $icon
 * @property string|null $color
 * @property bool $is_singleton
 * @property bool $versioning
 * @property bool $approvals_required
 * @property int|null $revision_retention_count
 * @property int|null $revision_retention_days
 * @property array<string, mixed>|null $form_layout
 * @property string|null $preview_url
 * @property int $sort_order
 * @property CarbonImmutable|null $deleted_at
 */
class Collection extends Model implements Sortable
{
    /** @use HasFactory<CollectionFactory> */
    use HasFactory, HasResourceGrantSourceIdentityTrait, LogsApplicationActivityTrait, SoftDeletes;

    use SortableTrait;

    /**
     * @var array<string, mixed>
     */
    public array $sortable = [
        'order_column_name' => 'sort_order',
        'sort_when_creating' => true,
    ];

    protected $table = 'collections';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'status',
        'icon',
        'color',
        'is_singleton',
        'versioning',
        'approvals_required',
        'revision_retention_count',
        'revision_retention_days',
        'form_layout',
        'preview_url',
        'sort_order',
    ];

    /**
     * Collections visible in nav-style lists (pickers, public API index).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', CollectionStatusEnum::Active);
    }

    public function isActive(): bool
    {
        return $this->status === CollectionStatusEnum::Active;
    }

    /**
     * Keep the capacity check and insert together for every Eloquent creation path.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        return app(CollectionSchemaLimitService::class)->insertCollection(
            $this->getConnection(),
            fn (): bool => parent::performInsert($query),
        );
    }

    /**
     * Cascade soft-delete/restore to items when the collection is deleted or restored.
     */
    protected static function booted(): void
    {
        static::creating(function (Collection $collection): void {
            if ($collection->getConnection()->getSchemaBuilder()->hasColumn($collection->getTable(), 'organisation_id')) {
                $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
                $collection->organisation_id ??= is_string($teamId) ? $teamId : Organisation::DEFAULT_ID;
            }
        });

        static::created(function (Collection $collection): void {
            app(OutboundWebhookDispatcherService::class)->dispatchCollection('collection.created', $collection);
        });

        static::updated(function (Collection $collection): void {
            app(OutboundWebhookDispatcherService::class)->dispatchCollection('collection.updated', $collection);

            if ($collection->wasChanged('slug')) {
                app(PublicApiResponseCacheService::class)->bump((int) $collection->id);
            }
        });

        static::deleted(function (Collection $collection): void {
            app(OutboundWebhookDispatcherService::class)->dispatchCollection('collection.deleted', $collection);
        });

        static::forceDeleted(function (Collection $collection): void {
            app(OutboundWebhookDispatcherService::class)->dispatchCollection('collection.deleted', $collection);
        });

        static::deleting(function (Collection $collection): void {
            if ($collection->isForceDeleting()) {
                $collection->items()->withTrashed()->forceDelete();

                return;
            }

            $collection->items()->delete();
        });

        static::restoring(function (Collection $collection): void {
            $collection->items()->onlyTrashed()->restore();
        });
    }

    /**
     * @return HasMany<CollectionField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(CollectionField::class, 'collection_id')->orderBy('sort_order');
    }

    /**
     * @return HasMany<CollectionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CollectionItem::class, 'collection_id');
    }

    /**
     * Resolve route binding including soft-deleted collections.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $collection = $this->withTrashed()
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();

        if ($collection->trashed() && ! request()->routeIs(
            'collections.restore',
            'collections.force-delete',
        )) {
            throw (new ModelNotFoundException)->setModel(static::class, [$value]);
        }

        return $collection;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CollectionStatusEnum::class,
            'is_singleton' => 'boolean',
            'versioning' => 'boolean',
            'approvals_required' => 'boolean',
            'revision_retention_count' => 'integer',
            'revision_retention_days' => 'integer',
            'form_layout' => 'array',
        ];
    }
}
