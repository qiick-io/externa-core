<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Services\Api\ApiKeyServiceRootSelectionService;

/** The proposed human root and the existing access its grants cannot cover.
 *
 * @phpstan-import-type Loss from ApiKeyServiceRootSelectionService
 */
final readonly class ApiKeyServiceRootPlanData
{
    /**
     * @param  list<Loss>  $losses
     */
    public function __construct(
        public ?int $rootUserId,
        public array $losses = [],
    ) {}
}
