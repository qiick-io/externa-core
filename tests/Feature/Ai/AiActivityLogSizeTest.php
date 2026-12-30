<?php

declare(strict_types=1);

use App\Ai\Support\AiActivityLogger;
use App\Models\Activity;
use App\Models\User;

it('keeps an entry small whatever the tool call contained', function (): void {
    $user = User::factory()->create();
    $large = str_repeat('A', 5_000_000);
    $input = ['action' => 'create', 'collection_id' => 7, 'data_json' => $large];

    AiActivityLogger::toolDecision($user, 'ManageCollectionItems', $input, 'executed', 'failed', result: $large, conversationId: $large);
    AiActivityLogger::tool($user, 'ManageCollectionItems', [...$input, 'field_ids' => range(1, 100_000)], $large);

    [$decision, $tool] = Activity::query()->forEvent('ai_tool')->orderBy('id')->get()->all();
    expect(strlen((string) json_encode($decision->properties)))->toBeLessThan(200_000)
        ->and($decision->properties?->get('input'))->toMatchArray(['action' => 'create', 'collection_id' => 7])
        ->and($decision->properties?->get('input')['data_json'])->toHaveLength(4003)
        ->and($tool->properties?->get('input'))->toMatchArray(['truncated' => true])
        ->and(strlen((string) json_encode($tool->properties)))->toBeLessThan(20_000);
});
