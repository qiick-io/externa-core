<?php

declare(strict_types=1);

namespace App\Ai\Support;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * SSRF-safe remote GET: DNS pin via CURLOPT_CONNECT_TO + byte-capped body.
 *
 * A bounded disk sink caps decoded bytes, even when the response has no length.
 */
final class SafeRemoteFetcher
{
    /**
     * @param  array<string, string>  $headers
     * @return array{body: string, status: int, content_type: ?string}
     */
    public static function get(
        string $url,
        int $maxBytes,
        array $headers = [],
        bool $allowPrivateHosts = false,
        bool $enforceHostAllowlist = true,
        int $timeoutSeconds = 30,
    ): array {
        $authorized = SafeRemoteUrlValidator::authorize($url, $allowPrivateHosts, $enforceHostAllowlist);

        if ($authorized['error'] !== null) {
            throw new RuntimeException(preg_replace('/^Error:\s*/', '', $authorized['error']) ?: $authorized['error']);
        }

        /** @var string $host */
        $host = $authorized['host'];
        $temporaryFile = tmpfile();

        if ($temporaryFile === false) {
            throw new RuntimeException('Remote download failed.');
        }

        $stream = Utils::streamFor($temporaryFile);
        $sizeError = new RuntimeException('Remote file is too large (max '.(int) ($maxBytes / 1024 / 1024).' MB).');
        $sink = FnStream::decorate($stream, [
            'write' => static function (string $bytes) use ($stream, $maxBytes, $sizeError): int {
                if ($stream->tell() + strlen($bytes) > $maxBytes) {
                    throw $sizeError;
                }

                return $stream->write($bytes);
            },
        ]);

        try {
            $pending = Http::timeout($timeoutSeconds)
                ->connectTimeout(10)
                ->withOptions([
                    'allow_redirects' => false,
                    'http_errors' => false,
                    'sink' => $sink,
                    'progress' => static function (int $downloadSize, int $downloaded) use ($maxBytes, $sizeError): void {
                        if ($downloadSize > $maxBytes || $downloaded > $maxBytes) {
                            throw $sizeError;
                        }
                    },
                    'curl' => [
                        CURLOPT_CONNECT_TO => $authorized['curl_connect_to'],
                    ],
                ])
                ->withHeaders($headers);

            $response = $pending->get($authorized['url']);
            $contentLength = $response->header('Content-Length');
            $bodySize = $response->toPsrResponse()->getBody()->getSize();

            if ((is_numeric($contentLength) && (int) $contentLength > $maxBytes) || $bodySize > $maxBytes) {
                throw $sizeError;
            }

            $body = $response->body();
            if (strlen($body) > $maxBytes) {
                throw $sizeError;
            }

            return [
                'body' => $body,
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
            ];
        } catch (Throwable $exception) {
            if ($exception === $sizeError || $exception->getPrevious() === $sizeError) {
                throw $sizeError;
            }

            // Client messages can quote request headers (a sync source's Bearer token), so log
            // the exception class only and do not chain it into what callers report.
            Log::warning('SafeRemoteFetcher request failed', [
                'host' => $host,
                'error' => $exception::class,
            ]);

            throw new RuntimeException('Remote download failed.');
        } finally {
            $sink->close();
        }
    }
}
