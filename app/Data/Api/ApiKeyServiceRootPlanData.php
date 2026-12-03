<?php

declare(strict_types=1);

namespace App\Data\Api;

/** The proposed human root and the legacy rows its grants cannot cover. */
final readonly class ApiKeyServiceRootPlanData
{
    /**
     * @param  list<array{keyPublicId: string, collectionSlug: string|null, resource: string, rowIds: list<int>}>  $losses
     */
    public function __construct(
        public ?int $rootUserId,
        public array $losses = [],
    ) {}
}
