# Outbound webhooks

Configure the receiver URL and signing secret in **Settings → Integrations**. Use **Send test** to deliver a signed `ping`. Externa sends JSON by POST. The existing envelope has `id`, `type`, `created_at` (when the event occurred), and `data` (an object).

## Verify a delivery

Externa 1.6.0 sends three [Standard Webhooks](https://www.standardwebhooks.com/) headers.

| Header | Meaning |
| --- | --- |
| `webhook-id` | Event identifier. Every attempt for the same event uses this identifier. |
| `webhook-timestamp` | Unix time in seconds for the current attempt. |
| `webhook-signature` | One or more space-separated `v1,<base64 digest>` entries. |

Each digest is HMAC-SHA256 with the decoded `whsec_` key, over `webhook-id.webhook-timestamp.raw-body`. Pass the original request body bytes to the verifier before parsing or re-encoding JSON.

This PHP example uses the official [`standard-webhooks/standard-webhooks` library](https://packagist.org/packages/standard-webhooks/standard-webhooks). Call it with the original body, a map of header names to string values, and the secret from the receiver's secret store.

```php
use StandardWebhooks\Exception\WebhookVerificationException;
use StandardWebhooks\Webhook;

/** @param array<string, string> $headers */
function verifyExternaDelivery(string $rawBody, array $headers, string $secret): array
{
    $headers = array_change_key_case($headers, CASE_LOWER);
    $event = (new Webhook($secret))->verify($rawBody, $headers);

    if (! is_array($event)) {
        throw new WebhookVerificationException('Expected a JSON event object.');
    }

    return [$headers['webhook-id'], $event];
}
```

Return `400` for invalid signatures or timestamps. The library accepts a five-minute timestamp skew and verifies any matching `v1` signature. Use an atomic idempotency claim scoped to the Externa installation and `webhook-id` before applying side effects. Keep successful claims at least as long as the retry window and acknowledge already processed deliveries with a `2xx`. Return `2xx` after processing or durably queueing the event.

## Secrets and rotation

For a new receiver, click **Generate** to create a `whsec_` key containing 32 random bytes. Store the displayed value in both Externa and your receiver's secret store. A pasted `whsec_` key must be Base64 for 24 to 64 bytes. You can also generate a key from the command line.

```sh
php -r 'echo "whsec_", base64_encode(random_bytes(32)), PHP_EOL;'
```

Existing configured secrets keep their legacy HMAC behaviour. If an existing value is already a valid `whsec_` secret encoding 24–64 bytes, use it directly in the Standard Webhooks verifier. For any other saved value, including the 64-character hexadecimal keys produced by the old Generate button, derive its Standard Webhooks equivalent on the receiver with HKDF-SHA256, a 32-byte output, an empty salt, and the UTF-8 info string `externa-standard-webhooks-v1`. Use the saved hex text as the input. In PHP use `'whsec_'.base64_encode(hash_hkdf('sha256', $savedSecret, 32, 'externa-standard-webhooks-v1'))`. Keep that value in the receiver's secret store. Existing hex keys for 24 to 64 bytes can also be pasted back into the settings form.

To rotate, let the receiver verify using either the new key or the current key. Then save the new `whsec_` secret for the same URL in Externa. For 24 hours Externa signs with both the current and immediately previous keys. After the overlap, remove the previous key from your receiver. If a key has leaked and must stop signing immediately, clear and save the URL first, then save the URL with a new secret and remove the leaked key from your receiver.

The legacy headers `X-Externa-Signature` and `X-Externa-Signature-V2` use the current configured text as their single key. Move receivers to Standard Webhooks verification before rotating if they need uninterrupted verification. Externa 1.7.0 removes `X-Externa-Signature`.

## Retries and paused endpoints

Newly queued events receive up to ten attempts. The delay grows from about five seconds to 24 hours between attempts, with jitter. The full retry window is about 76 hours. Redirects count as failed attempts.

A `410 Gone` pauses the endpoint immediately. Ten consecutive failed HTTP responses over at least five days without a successful response also pause it. Review **Settings → Integrations** for the failure. Update the webhook URL or signing secret to resume future deliveries. Recent deliveries records skipped events and retries that were dropped after the configuration changed in flight.
