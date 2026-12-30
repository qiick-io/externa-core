<?php

declare(strict_types=1);

namespace App\Traits;

use Closure;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * Checks the arguments of a call against the types the tool publishes in its input schema.
 *
 * laravel/mcp only publishes the schema. A cast alone turns `[1, 2]` and `"1 OR 1=1"` into the id 1,
 * so the tool would answer about a record nobody asked for.
 */
trait ValidatesMcpArgumentsTrait
{
    /**
     * @throws ValidationException which laravel/mcp returns as a tool error naming the argument
     */
    protected function validateArgumentTypes(Request $request): void
    {
        $rules = [];

        foreach ((array) ($this->toArray()['inputSchema']['properties'] ?? []) as $name => $property) {
            $rules[$name] = ['nullable', ...$this->rulesForSchemaType($property['type'] ?? null)];
            $rules["{$name}.*"] = $this->rulesForSchemaType($property['items']['type'] ?? null);
        }

        $request->validate(array_filter($rules));
    }

    /**
     * A number sent as text (`"12"`) passes, and so does a number or a boolean where the schema asks
     * for text: the tools cast both without losing anything. Types no tool uses today are not checked.
     *
     * @return list<string|Closure>
     */
    private function rulesForSchemaType(mixed $type): array
    {
        return match ($type) {
            'integer', 'boolean', 'array' => [$type],
            'string' => [static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_scalar($value)) {
                    $fail('validation.string')->translate();
                }
            }],
            default => [],
        };
    }
}
