<?php

declare(strict_types=1);

namespace App\Data\Api;

/** The proposed change shown to the operator, and the resulting identity after confirmation. */
final readonly class ApiKeyServicePrincipalReplacementData
{
    public function __construct(
        public string $servicePrincipalId,
        public ApiKeyServiceRootPlanData $impact,
        public string $confirmation,
        public ?string $replacementPrincipalId = null,
    ) {}
}
