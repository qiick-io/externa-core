<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Activity;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Activity\ActivityLogPublicIdentifierService;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serialize an activity log entry for the admin audit UI.
 *
 * Soft-deleted or organisation-perimeter-hidden causers stay null. Subject and
 * causer identifiers that leave the resource are public UUIDs when available
 * (`public_id`, `uuid`, or a UUID primary key), never bigint keys; subject types
 * are short class basenames, never FQCNs.
 *
 * @mixin Activity
 */
class ActivityLogResource extends JsonResource
{
    /**
     * Transform the activity record into a display-friendly array.
     *
     * @return array{
     *     id: int,
     *     event: string|null,
     *     description: string|null,
     *     log_name: string|null,
     *     created_at: string|null,
     *     causer: mixed,
     *     subject: mixed,
     *     changes: array<string, mixed>,
     *     properties: array{ip: mixed, user_agent: mixed, meta: array<string, mixed>}
     * }
     */
    public function toArray(Request $request): array
    {
        $properties = $this->properties?->toArray() ?? [];
        $meta = collect($properties)
            ->except(['ip', 'user_agent'])
            ->all();
        $identifiers = app(ActivityLogPublicIdentifierService::class);

        return [
            'id' => $this->id,
            'event' => $this->event,
            'description' => $this->description,
            'log_name' => $this->log_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'causer' => $this->whenLoaded('causer', function () use ($identifiers) {
                $causer = $this->causer;

                if (! $causer instanceof User || $causer->trashed()) {
                    return null;
                }

                return [
                    'id' => $identifiers->for($causer),
                    'name' => $causer->name,
                    'email' => $causer->email,
                ];
            }),
            'subject' => $this->whenLoaded('subject', fn () => $this->subject !== null ? [
                'type' => class_basename((string) $this->subject_type),
                'id' => $identifiers->for($this->subject),
                'label' => $this->resolveSubjectLabel($this->subject, $identifiers),
            ] : null),
            'changes' => $this->readableChanges($request),
            'properties' => [
                'ip' => $properties['ip'] ?? null,
                'user_agent' => $properties['user_agent'] ?? null,
                // Manual activity() events store payload here (e.g. body_preview), not in attribute_changes.
                'meta' => $meta,
            ],
        ];
    }

    /**
     * The logged changes, with the draft of a collection item cut to the fields the viewer may read.
     *
     * @return array<string, mixed>
     */
    private function readableChanges(Request $request): array
    {
        $changes = $this->attribute_changes?->toArray() ?? [];

        if (! in_array($this->subject_type, [(new CollectionItem)->getMorphClass(), CollectionItem::class], true)) {
            return $changes;
        }

        foreach (['attributes', 'old'] as $side) {
            if (is_array($changes[$side] ?? null) && isset($changes[$side]['draft_data'])) {
                $changes[$side]['draft_data'] = $this->readableDraft($request, $changes[$side]['draft_data']);
            }
        }

        return $changes;
    }

    /** @return array<string, mixed>|null null when the viewer may not read the item, or it no longer exists */
    private function readableDraft(Request $request, mixed $draft): ?array
    {
        $draft = is_string($draft) ? json_decode($draft, true) : $draft;
        $item = CollectionItem::withTrashed()->find($this->subject_id);
        $collection = $item === null ? null : Collection::withTrashed()->find($item->collection_id);

        if (! is_array($draft) || $item === null || $collection === null) {
            return null;
        }

        $permissions = app(CollectionPermissionEnforcerService::class);
        $rules = $permissions->resolveRules($request, $collection);
        $isReadable = $rules !== null && $permissions->isCollectionReadable($request, $collection)
            && ($rules['item_filter'] === null || $permissions->isItemReadable($request, $collection, $item));

        return $isReadable ? $permissions->stripData($request, $collection, $draft) : null;
    }

    /**
     * Resolve a human-readable label for an activity subject model.
     */
    protected function resolveSubjectLabel(Model $subject, ActivityLogPublicIdentifierService $identifiers): string
    {
        if ($subject instanceof User) {
            return $subject->name;
        }

        if (isset($subject->name) && is_string($subject->name) && trim($subject->name) !== '') {
            return trim($subject->name);
        }

        return $identifiers->for($subject) ?? 'record';
    }
}
