<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Closure;
use LogicException;

/** Limits unattended provisioning to one explicitly fenced import boundary. */
final class ResourceGrantImportContextService
{
    private ?string $organisationId = null;

    private ?int $replacementManagerId = null;

    private ?string $compatibilityKeyPublicId = null;

    /**
     * @template Result
     *
     * @param  Closure(): Result  $import
     * @return Result
     */
    public function run(
        string $organisationId,
        Closure $import,
        ?int $replacementManagerId = null,
        ?string $compatibilityKeyPublicId = null,
    ): mixed {
        if ($this->organisationId !== null) {
            throw new LogicException('A resource grant import is already in progress.');
        }

        $this->organisationId = $organisationId;
        $this->replacementManagerId = $replacementManagerId;
        $this->compatibilityKeyPublicId = $compatibilityKeyPublicId;

        try {
            return $import();
        } finally {
            $this->organisationId = null;
            $this->replacementManagerId = null;
            $this->compatibilityKeyPublicId = null;
        }
    }

    public function isProvisioning(?string $organisationId): bool
    {
        return $organisationId !== null && $this->organisationId === $organisationId;
    }

    public function replacementManager(?string $organisationId): ?int
    {
        return $this->isProvisioning($organisationId) ? $this->replacementManagerId : null;
    }

    public function compatibilityRevocation(?string $organisationId): ?string
    {
        return $this->isProvisioning($organisationId) ? $this->compatibilityKeyPublicId : null;
    }
}
