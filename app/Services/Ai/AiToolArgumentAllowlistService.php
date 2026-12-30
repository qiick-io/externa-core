<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolInputDelta;
use Laravel\Ai\Streaming\Events\ToolInputError;

/**
 * Keeps only the arguments a tool's schema declares, each with a value of its declared type.
 * A key the model invents (such as a password) and a value of the wrong shape (such as an object
 * where a string is declared) are dropped, and every URL argument is cut to its scheme, host,
 * port and path, wherever a tool call is stored, replayed from stored history, parked for MCP
 * approval, logged or streamed to the browser. The call is marked so that LogsAiToolUseTrait
 * refuses it if an approval resumes it. Cutting the URL does not depend on recognising a
 * credential: user info, the query string and the fragment never reach a stored copy.
 */
class AiToolArgumentAllowlistService
{
    /**
     * Set to `true` on a call that lost an argument. The key is undeclared too, so such a stored
     * call is refused when an approval resumes it instead of running without the argument. It
     * holds no names or values: a model-supplied key or value never survives under it.
     */
    public const REMOVED_ARGUMENTS_KEY = 'undeclared_arguments_removed';

    /**
     * Arguments earlier releases accepted. Diagnostics may name these; any other undeclared name
     * was chosen by the model, could itself be a secret, and is only counted.
     *
     * @var list<string>
     */
    public const RETIRED_ARGUMENTS = ['password', 'password_confirmation', 'auth_bearer', 'auth_header'];

    /** Query parameter names that carry a credential, matched exactly (lower case). */
    private const CREDENTIAL_QUERY_NAMES = ['key', 'sig', 'pwd', 'pass', 'sid', 'auth', 'authorization'];

    /** Query parameter name fragments that carry a credential (after `-` is read as `_`). */
    private const string CREDENTIAL_QUERY_PATTERN = '/token|secret|passw|api_?key|apikey|signature|bearer|jwt|credential|session/i';

    /** More query parameters than this is not a URL the assistant needs; it fails closed. */
    private const int MAX_QUERY_PARAMETERS = 100;

    /** @var array<string, array<string, array<mixed>>> declared properties by registered tool name */
    private array $properties = [];

    public function __construct(private readonly AiToolRegistryService $registry) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function arguments(string $tool, array $arguments): array
    {
        return $this->filtered($tool, $arguments, isCuttingUrls: true);
    }

    /**
     * The arguments an approved call runs with when only URL cutting changed the stored copy:
     * declared, well-formed values with full URLs. Null when nothing was cut, or when anything
     * else was dropped (that call is refused anyway). The caller must keep it encrypted and
     * single use; it must never be stored, shown, streamed or logged in clear.
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>|null
     */
    public function executionArguments(string $tool, array $arguments): ?array
    {
        $full = $this->filtered($tool, $arguments, isCuttingUrls: false);

        return array_key_exists(self::REMOVED_ARGUMENTS_KEY, $full) || $full === $this->arguments($tool, $arguments) ? null : $full;
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    private function filtered(string $tool, array $arguments, bool $isCuttingUrls): array
    {
        $properties = $this->properties($tool);
        $allowlisted = [];

        foreach ($arguments as $name => $value) {
            if ($name !== self::REMOVED_ARGUMENTS_KEY && isset($properties[$name]) && $this->isValid((string) $name, $properties[$name], $value)) {
                $allowlisted[$name] = $value;
            }
        }

        foreach ($allowlisted as $name => $value) {
            if ($isCuttingUrls && $this->isUrlArgument((string) $name) && is_string($value)) {
                $stored = $this->storedUrl($value);

                if ($stored === null) {
                    unset($allowlisted[$name]);
                } else {
                    $allowlisted[$name] = $stored;
                }
            }
        }

        // Anything dropped or cut, an earlier marker included, leaves only a fixed marker behind.
        if ($allowlisted !== $arguments) {
            $allowlisted[self::REMOVED_ARGUMENTS_KEY] = true;
        }

        return $allowlisted;
    }

    /**
     * Declared URL arguments whose value carries credentials; a live call with one must not run or be recorded.
     *
     * @param  array<mixed>  $arguments
     * @return list<string>
     */
    public function credentialUrlArguments(string $tool, array $arguments): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys(array_intersect_key($arguments, $this->properties($tool)))),
            fn (string $name): bool => $this->isUrlArgument($name) && is_string($arguments[$name]) && $this->hasCredentials($arguments[$name]),
        ));
    }

    /**
     * The name diagnostics may show for an argument: a declared or retired name, else "other".
     */
    public function reportableName(string $tool, string $name): string
    {
        return isset($this->properties($tool)[$name]) || in_array($name, [...self::RETIRED_ARGUMENTS, self::REMOVED_ARGUMENTS_KEY], true)
            ? $name
            : 'other';
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function properties(string $tool): array
    {
        if (isset($this->properties[$tool])) {
            return $this->properties[$tool];
        }

        $definition = $this->registry->get($tool);

        if ($definition === null) {
            // Not cached: unknown names (from old or hostile rows) all declare nothing.
            return [];
        }

        $properties = [];

        foreach ((array) ($definition->inputSchema()['properties'] ?? []) as $name => $property) {
            $properties[(string) $name] = is_array($property) ? $property : [];
        }

        return $this->properties[$tool] = $properties;
    }

    /**
     * @param  array<mixed>  $property
     */
    private function isValid(string $name, array $property, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        $isValid = match ($property['type'] ?? null) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
            'array' => is_array($value) && array_is_list($value)
                && array_filter($value, fn (mixed $item): bool => ! $this->isValid($name, (array) ($property['items'] ?? []), $item)) === [],
            default => is_scalar($value),
        };

        return $isValid;
    }

    /**
     * The copy of a URL that may be stored, shown, streamed or logged: scheme, host, port and path
     * only. User info, the query string and the fragment are dropped whatever their names, so no
     * stored copy depends on recognising a credential. Null when PHP finds no scheme and host.
     * A token placed in the path cannot be told apart from an ordinary path and is kept.
     */
    public function storedUrl(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }

    public function isUrlArgument(string $name): bool
    {
        return $name === 'url' || str_ends_with($name, '_url');
    }

    /**
     * Best-effort refusal on the live call path only: whether a URL carries user info, a
     * credential-named query or fragment parameter, an ambiguous parameter name (a decoded control
     * character such as NUL, where PHP would cut the name), or more than MAX_QUERY_PARAMETERS
     * parameters, or whether PHP cannot parse it; all fail closed. Stored copies do not rely on
     * this check: storedUrl() drops the query and fragment whatever their names.
     */
    public function hasCredentials(string $url): bool
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts)) {
            return true;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return true;
        }

        // A fragment such as `#/callback?access_token=` or `#?token=` is split on `?` as well.
        $parameters = ($parts['query'] ?? '').'&'.($parts['fragment'] ?? '');

        // Counted before anything is split, so an oversized value allocates nothing.
        if (substr_count($parameters, '&') + substr_count($parameters, ';') + substr_count($parameters, '?') > self::MAX_QUERY_PARAMETERS) {
            return true;
        }

        foreach (preg_split('/[&;?]/', $parameters, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
            // Normalised the way PHP reads a parameter name (decoded once, leading spaces dropped,
            // spaces and dots read as `_`), plus `-` read as `_`; every bracket segment is checked.
            $name = ltrim(urldecode(explode('=', $pair, 2)[0]), ' ');

            if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
                return true;
            }

            $name = strtolower(str_replace([' ', '.', '-'], '_', $name));

            foreach (preg_split('/[\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $segment) {
                if (in_array($segment, self::CREDENTIAL_QUERY_NAMES, true) || preg_match(self::CREDENTIAL_QUERY_PATTERN, $segment) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the tool is in the registry, so its schema can filter arguments for an audit entry.
     */
    public function isRegistered(string $tool): bool
    {
        return $this->properties($tool) !== [] || $this->registry->get($tool) !== null;
    }

    /**
     * Arguments as the chat shows them: declared only, with credential-named values redacted.
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function displayed(string $tool, array $arguments): array
    {
        return app(AiToolArgumentRedactorService::class)->redactCredentials($this->arguments($tool, $arguments));
    }

    /**
     * The tool calls of one stored step. When this changes them, the caller must also empty the
     * step's `replay_blocks`: those raw provider blocks still carry the dropped keys, and without
     * them the SDK rebuilds the turn from the calls.
     *
     * @param  array<mixed>  $toolCalls
     * @return array<mixed>
     */
    public function toolCalls(array $toolCalls): array
    {
        return array_map(fn (mixed $toolCall): mixed => is_array($toolCall) && is_array($toolCall['arguments'] ?? null)
            ? [...$toolCall, 'arguments' => $this->arguments((string) ($toolCall['name'] ?? ''), $toolCall['arguments'])]
            : $toolCall, $toolCalls);
    }

    /**
     * The SSE data line the requester receives for a stream event, or null to send nothing.
     * Built from a copy: the SDK still runs and stores the original event.
     */
    public function streamPayload(StreamEvent $event): ?string
    {
        return match (true) {
            $event instanceof ToolCall => (string) json_encode([
                ...$event->toArray(),
                'arguments' => $this->displayed($event->toolCall->name, $event->toolCall->arguments),
            ]),
            $event instanceof ToolApprovalRequest => (string) json_encode([
                ...$event->toArray(),
                'approvals' => $event->pendingApprovals->values()->map(fn (PendingApproval $approval): array => [
                    ...$approval->toArray(),
                    'arguments' => $this->displayed($approval->tool, $approval->arguments),
                ])->all(),
            ]),
            // Argument JSON as the model types it cannot be allowlisted; the chat UI does not read it.
            $event instanceof ToolInputDelta => null,
            $event instanceof ToolInputError => (string) json_encode([...$event->toArray(), 'input' => '']),
            default => (string) $event,
        };
    }
}
