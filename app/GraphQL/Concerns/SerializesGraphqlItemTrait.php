<?php

namespace App\GraphQL\Concerns;

use App\Services\Collections\CollectionItemDataRuleBuilderService;
use Illuminate\Validation\ValidationException;

trait SerializesGraphqlItemTrait
{
    /**
     * The `data` argument: the JSON scalar accepts any value, but an item needs an object.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected function fieldMap(mixed $data): array
    {
        if (! CollectionItemDataRuleBuilderService::isFieldMap($data)) {
            throw ValidationException::withMessages(['data' => [CollectionItemDataRuleBuilderService::fieldMapMessage()]]);
        }

        return $data;
    }

    /**
     * Lighthouse's DateTime scalar only accepts `Y-m-d H:i:s`, while
     * CollectionItemResource emits ISO-8601; convert the item timestamps.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withGraphqlTimestamps(array $payload): array
    {
        foreach (['created_at', 'updated_at', 'published_at'] as $key) {
            if (! empty($payload[$key]) && is_string($payload[$key])) {
                $payload[$key] = date('Y-m-d H:i:s', (int) strtotime($payload[$key]));
            }
        }

        return $payload;
    }
}
