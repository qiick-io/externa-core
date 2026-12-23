<?php

namespace App\Http\Resources\Admin;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * Serialize an activity log entry for the admin audit UI.
 *
 * @mixin Activity
 */
class ActivityLogResource extends JsonResource
{
    /**
     * Transform the activity record into a display-friendly array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $properties = $this->properties?->toArray() ?? [];
        $meta = collect($properties)
            ->except(['ip', 'user_agent'])
            ->all();

        return [
            'id' => $this->id,
            'event' => $this->event,
            'description' => $this->description,
            'log_name' => $this->log_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'causer' => $this->whenLoaded('causer', fn () => $this->causer instanceof User ? [
                'id' => $this->causer->id,
                'name' => $this->causer->name,
                'email' => $this->causer->email,
            ] : null),
            'subject' => $this->whenLoaded('subject', fn () => $this->subject !== null ? [
                'type' => class_basename($this->subject_type),
                'id' => $this->subject_id,
                'label' => $this->resolveSubjectLabel($this->subject),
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
    protected function resolveSubjectLabel(Model $subject): string
    {
        if ($subject instanceof User) {
            return $subject->name;
        }

        if (isset($subject->name) && is_string($subject->name) && trim($subject->name) !== '') {
            return trim($subject->name);
        }

        return '#'.$subject->getKey();
    }
}
