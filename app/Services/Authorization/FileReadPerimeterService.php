<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\File;
use Illuminate\Database\Eloquent\Builder;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\PerimeterEvaluatorService;

/** Intersects live file decisions with the compatibility reader before metadata or bytes leave Externa. */
final readonly class FileReadPerimeterService
{
    public function __construct(
        private PerimeterEvaluatorService $perimeter,
        private ResourceGrantRollbackService $rollback,
        private TeamContextContract $teams,
    ) {}

    public function allows(File $file, string $action): bool
    {
        if (! $this->rollback->requiresHttpIntersection()) {
            return true;
        }

        $organisationId = $file->getRawOriginal('organisation_id');
        $fileId = $file->getRawOriginal('uuid');

        if (! is_string($organisationId) || ! is_string($fileId)) {
            return false;
        }

        $request = new PerimeterRequestData(
            ExternaResourceRegistryService::FILES, $action, $organisationId, new ResourceScopeData('file', $fileId),
        );

        return $this->perimeter->constraintFor($request)->query()->useWritePdo()->where('record_key', $file->id)->exists();
    }

    /** @param Builder<File> $files */
    public function constrain(Builder $files): void
    {
        if (! $this->rollback->requiresHttpIntersection()) {
            return;
        }

        $organisationId = $this->teams->currentId();
        $allowed = is_string($organisationId) ? $this->perimeter->constraintFor(new PerimeterRequestData(
            ExternaResourceRegistryService::FILES, 'read', $organisationId, new ResourceScopeData('boundary'),
        ))->query() : null;
        $files->useWritePdo()->whereIn($files->getModel()->getQualifiedKeyName(), $allowed?->select('record_key') ?? []);
    }
}
