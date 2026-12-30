<?php

declare(strict_types=1);

namespace App\Data;

/** Snapshot of one endpoint configuration, with secrets still encrypted. */
final readonly class OutboundWebhookEndpointData
{
    public function __construct(
        public string $url,
        public string $revision,
        public ?string $ciphertext,
        public ?string $previousCiphertext,
        public bool $isDisabled,
    ) {}
}
