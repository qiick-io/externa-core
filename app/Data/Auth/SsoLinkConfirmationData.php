<?php

declare(strict_types=1);

namespace App\Data\Auth;

/**
 * Session-only confirmation for an identity validated by the OIDC callback.
 */
final readonly class SsoLinkConfirmationData
{
    public function __construct(
        public string $id,
        public int $userId,
        public string $email,
        public string $proof,
        public string $issuer,
        public string $clientId,
        public string $subject,
        public bool $isSettingsLink,
        public int $expiresAt,
    ) {}
}
