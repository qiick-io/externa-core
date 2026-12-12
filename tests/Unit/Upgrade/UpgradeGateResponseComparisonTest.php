<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/upgrade-gate/response.php';

/**
 * The upgrade gate's documented 1.6 GraphQL change may only replace a masked error. Anything that
 * discloses data must stay a violation.
 */
function gateGraphqlError(string $message, string $field): array
{
    return ['message' => $message, 'locations' => [['line' => 1, 'column' => 3]], 'path' => [$field]];
}

function compareGateFixture(string $actor, array $before, array $after, string $source = 'v1.5.10'): array
{
    ob_start();

    try {
        return compareGateResponses([$actor => $before], [$actor => $after], [], [], $source);
    } finally {
        ob_end_clean();
    }
}

it('accepts a masked GraphQL denial that now shows the policy message with the same null data', function (): void {
    $masked = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'item')], 'data' => ['item' => null]]];
    $policy = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('This action is unauthorized for the collection.', 'item')], 'data' => ['item' => null]]];

    expect(compareGateFixture('anonymous', ['graphql:archive:detail:5' => $masked], ['graphql:archive:detail:5' => $policy]))->toBe([])
        ->and(compareGateFixture('anonymous', ['graphql:archive:detail:5' => $masked], ['graphql:archive:detail:5' => $policy], 'v1.6.0'))
        ->toHaveCount(1);
});

it('refuses a masked GraphQL denial that now returns data or another message', function (array $after): void {
    $masked = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'items')]]];

    expect(compareGateFixture('anonymous', ['graphql:archive:list:en' => $masked], ['graphql:archive:list:en' => $after]))
        ->toHaveCount(1);
})->with([
    'data disclosed' => [['status' => 200, 'body' => ['data' => ['items' => ['data' => [['id' => '5']], 'meta' => ['total' => 1]]]]]],
    'other message' => [['status' => 200, 'body' => ['errors' => [gateGraphqlError('Validation failed.', 'items')]]]],
]);

it('accepts a null GraphQL item only while REST still answers 404 for the same item', function (int $restAfter, int $violations): void {
    $before = [
        'graphql:newsroom:detail:2' => ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'item')], 'data' => ['item' => null]]],
        'rest:newsroom:detail:2' => ['status' => 404, 'body' => ['message' => '']],
    ];
    $after = [
        'graphql:newsroom:detail:2' => ['status' => 200, 'body' => ['data' => ['item' => null]]],
        'rest:newsroom:detail:2' => ['status' => $restAfter, 'body' => $restAfter === 404 ? ['message' => ''] : ['data' => ['id' => 2]]],
    ];

    expect(compareGateFixture('key:filtered', $before, $after))->toHaveCount($violations);
})->with([
    'filtered in both releases' => [404, 0],
    'readable after the upgrade' => [200, 2],
]);
