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
 * A key the model invents (such as a password), a value of the wrong shape (such as an object
 * where a string is declared) and a URL that carries credentials are dropped wherever a tool
 * call is stored, replayed from stored history, parked for MCP approval or streamed to the
 * browser, and the call is marked so that LogsAiToolUseTrait refuses it if an approval resumes it.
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

    /** Query parameter name fragments that carry a credential. */
    private const string CREDENTIAL_QUERY_PATTERN = '/token|secret|passw|api_?key|apikey|signature|bearer|jwt|credential|session/i';

    /** @var array<string, array<string, array<mixed>>> declared properties by registered tool name */
    private array $properties = [];

    public function __construct(private readonly AiToolRegistryService $registry) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function arguments(string $tool, array $arguments): array
    {
        $properties = $this->properties($tool);
        $allowlisted = [];

        foreach ($arguments as $name => $value) {
            if ($name !== self::REMOVED_ARGUMENTS_KEY && isset($properties[$name]) && $this->isValid((string) $name, $properties[$name], $value)) {
                $allowlisted[$name] = $value;
            }
        }

        // Anything dropped, an earlier marker included, leaves only a fixed marker behind.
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

        return $isValid && ! ($this->isUrlArgument($name) && is_string($value) && $this->hasCredentials($value));
    }

    private function isUrlArgument(string $name): bool
    {
        return $name === 'url' || str_ends_with($name, '_url');
    }

    /**
     * A URL with user info (`user:pass@`) or a credential-named query parameter. A token placed
     * in the path cannot be told apart from an ordinary path and is kept as URL data.
     */
    private function hasCredentials(string $url): bool
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts)) {
            return str_contains($url, '@');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return true;
        }

        parse_str($parts['query'] ?? '', $query);

        foreach (array_keys($query) as $parameter) {
            $parameter = strtolower((string) $parameter);

            if (in_array($parameter, self::CREDENTIAL_QUERY_NAMES, true) || preg_match(self::CREDENTIAL_QUERY_PATTERN, $parameter) === 1) {
                return true;
            }
        }

        return false;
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
