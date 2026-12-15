<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use Qiick\Outbound\Webhooks\SignedWebhook;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookSecret;
use SensitiveParameter;

/** Keeps the legacy HMAC key separate from its Standard Webhooks representation. */
class OutboundWebhookSigningService
{
    private const string LEGACY_KEY_CONTEXT = 'externa-standard-webhooks-v1';

    public function __construct(private readonly StandardWebhookSigner $signer) {}

    public function sign(
        string $eventId,
        int $timestamp,
        string $body,
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] ?string $previousSecret,
    ): SignedWebhook {
        $active = $this->standardSecret($secret);
        $previous = $previousSecret === null ? null : $this->standardSecret($previousSecret);
        $secrets = [$active];

        if ($previous !== null && ! hash_equals($active->signingKey(), $previous->signingKey())) {
            $secrets[] = $previous;
        }

        return $this->signer->sign($eventId, $timestamp, $body, $secrets);
    }

    /** Older settings accepted any non-empty text, including malformed whsec_-looking strings. */
    private function standardSecret(#[SensitiveParameter] string $secret): WebhookSecret
    {
        try {
            return WebhookSecret::parse($secret);
        } catch (WebhookException) {
            $key = hash_hkdf('sha256', $secret, 32, self::LEGACY_KEY_CONTEXT);

            return WebhookSecret::parse('whsec_'.base64_encode($key));
        }
    }
}
