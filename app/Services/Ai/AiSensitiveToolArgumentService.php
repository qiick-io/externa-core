<?php

declare(strict_types=1);

namespace App\Services\Ai;

use DateTimeInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Keeps the values of `writeOnly` tool arguments (credentials such as a Bearer token) out of
 * everything that is stored, streamed or replayed. A call that runs at once uses the value in
 * memory and is stored with REDACTED. A call that waits for approval is stored with a sealed
 * reference instead: the value lives encrypted in the cache only until the approval expires,
 * and the tool takes it back exactly once when the approved call runs.
 */
class AiSensitiveToolArgumentService
{
    public const REDACTED = '[redacted]';

    private const SEALED_PREFIX = '[sealed:';

    private const CACHE_PREFIX = 'ai-sealed-tool-argument:';

    /** Length of the random cache reference in a sealed value. */
    private const REFERENCE_LENGTH = 40;

    /** @var array<string, list<string>> sensitive argument names by tool name */
    private array $names = [];

    public function __construct(private readonly AiToolRegistryService $registry) {}

    /**
     * @return list<string>
     */
    public function names(string $tool): array
    {
        if (! isset($this->names[$tool])) {
            $properties = (array) ($this->registry->get($tool)?->inputSchema()['properties'] ?? []);
            $this->names[$tool] = array_values(array_map('strval', array_keys(array_filter(
                $properties,
                fn (mixed $property): bool => is_array($property) && ($property['writeOnly'] ?? false) === true,
            ))));
        }

        return $this->names[$tool];
    }

    /**
     * Replace every sensitive value with REDACTED. With $isKeepingSealed, a sealed reference stays
     * (a paused approval still needs it); otherwise it is redacted too (the call has been decided).
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function redact(string $tool, array $arguments, bool $isKeepingSealed = true): array
    {
        foreach ($this->names($tool) as $name) {
            $value = $arguments[$name] ?? null;

            if ($value === null || $value === '' || $value === self::REDACTED || ($isKeepingSealed && $this->isSealed($value))) {
                continue;
            }

            $arguments[$name] = self::REDACTED;
        }

        return $arguments;
    }

    /**
     * Move every sensitive value of a call that waits for approval into the encrypted cache until
     * $until, leaving a sealed reference in the arguments.
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function seal(string $tool, array $arguments, DateTimeInterface $until): array
    {
        foreach ($this->names($tool) as $name) {
            $value = $arguments[$name] ?? null;

            if (! is_string($value) || $value === '' || $value === self::REDACTED || $this->isSealed($value)) {
                continue;
            }

            $reference = Str::random(self::REFERENCE_LENGTH);
            Cache::put(self::CACHE_PREFIX.$reference, Crypt::encryptString((string) json_encode([$tool, $name, $value])), $until);
            $arguments[$name] = self::SEALED_PREFIX.$reference.']';
        }

        return $arguments;
    }

    /**
     * Restore the sealed values of an approved call, once. Returns the arguments and the names
     * whose value is no longer available (redacted, expired, already used or sealed for another
     * tool or argument): such a call must not run.
     *
     * @param  array<mixed>  $arguments
     * @return array{0: array<mixed>, 1: list<string>}
     */
    public function unseal(string $tool, array $arguments): array
    {
        $unavailable = [];

        foreach ($this->names($tool) as $name) {
            $value = $arguments[$name] ?? null;

            if ($value === self::REDACTED) {
                $unavailable[] = $name;

                continue;
            }

            if (! $this->isSealed($value)) {
                continue;
            }

            $restored = $this->pull((string) $value, $tool, $name);

            if ($restored === null) {
                $unavailable[] = $name;

                continue;
            }

            $arguments[$name] = $restored;
        }

        return [$arguments, $unavailable];
    }

    private function isSealed(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::SEALED_PREFIX) && str_ends_with($value, ']');
    }

    private function pull(string $sealed, string $tool, string $name): ?string
    {
        $key = self::CACHE_PREFIX.substr($sealed, strlen(self::SEALED_PREFIX), -1);
        $encrypted = Cache::get($key);

        if (! is_string($encrypted)) {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($encrypted), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($payload) || ($payload[0] ?? null) !== $tool || ($payload[1] ?? null) !== $name || ! is_string($payload[2] ?? null)) {
            return null;
        }

        Cache::forget($key);

        return $payload[2];
    }
}
