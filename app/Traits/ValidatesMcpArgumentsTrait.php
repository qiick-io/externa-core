<?php

declare(strict_types=1);

namespace App\Traits;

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
    /** Laravel rules by JSON Schema type. A number sent as text (`"12"`) still passes. */
    private const array RULES_BY_SCHEMA_TYPE = [
        'integer' => 'integer',
        'string' => 'string',
        'boolean' => 'boolean',
        'array' => 'array',
    ];

    /**
     * @throws ValidationException which laravel/mcp returns as a tool error naming the argument
     */
    protected function validateArgumentTypes(Request $request): void
    {
        $rules = [];

        foreach ((array) ($this->toArray()['inputSchema']['properties'] ?? []) as $name => $property) {
            $rules[$name] = ['nullable', self::RULES_BY_SCHEMA_TYPE[$property['type']]];

            if (isset($property['items']['type'])) {
                $rules["{$name}.*"] = [self::RULES_BY_SCHEMA_TYPE[$property['items']['type']]];
            }
        }

        $request->validate($rules);
    }
}
