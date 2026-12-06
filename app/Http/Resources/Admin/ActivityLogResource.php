<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Serialize an activity log entry for the admin audit UI.
 *
 * Soft-deleted or organisation-perimeter-hidden causers stay null. Subject and
 * causer identifiers that leave the resource are public UUIDs when available,
 * never bigint keys; subject types are short class basenames, never FQCNs.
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

        return [
            // Spatie activity_log has no public_id yet; the Ask AI seed still needs a stable row key.
            'id' => $this->id,
            'event' => $this->event,
            'description' => $this->description,
            'log_name' => $this->log_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'causer' => $this->whenLoaded('causer', function () {
                $causer = $this->causer;

                if (! $causer instanceof User || $causer->trashed()) {
                    return null;
                }

                return [
                    'id' => $this->publicIdFor($causer),
                    'name' => $causer->name,
                    'email' => $causer->email,
                ];
            }),
            'subject' => $this->whenLoaded('subject', fn () => $this->subject !== null ? [
                'type' => class_basename((string) $this->subject_type),
                'id' => $this->publicIdFor($this->subject),
                'label' => $this->resolveSubjectLabel($this->subject),
            ] : null),
            'changes' => $this->attribute_changes?->toArray() ?? [],
            'properties' => [
                'ip' => $properties['ip'] ?? null,
                'user_agent' => $properties['user_agent'] ?? null,
                // Manual activity() events store payload here (e.g. body_preview), not in attribute_changes.
                'meta' => $meta,
            ],
        ];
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

        return $this->publicIdFor($subject) ?? 'record';
    }

    /**
     * A public UUID from the model's public_id or from a UUID primary key.
     */
    private function publicIdFor(?Model $model): ?string
    {
        if ($model === null) {
            return null;
        }

        if (array_key_exists('public_id', $model->getAttributes())) {
            $publicId = $model->getAttribute('public_id');

            if (is_string($publicId) && Str::isUuid($publicId)) {
                return $publicId;
            }
        }

        $databaseKey = $model->getKey();

        return is_string($databaseKey) && Str::isUuid($databaseKey) ? $databaseKey : null;
    }
}
