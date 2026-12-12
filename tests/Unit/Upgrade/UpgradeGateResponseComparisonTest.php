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

function gateRestDenial(): array
{
    return ['status' => 403, 'body' => ['message' => 'This action is unauthorized for the collection.']];
}

it('accepts a masked GraphQL denial only when REST shows the same policy denial in both releases', function (array $rest, string $source, int $violations): void {
    $masked = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'item')], 'data' => ['item' => null]]];
    $policy = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('This action is unauthorized for the collection.', 'item')], 'data' => ['item' => null]]];

    expect(compareGateFixture('anonymous',
        ['graphql:archive:detail:5' => $masked, 'rest:archive:detail:5' => $rest],
        ['graphql:archive:detail:5' => $policy, 'rest:archive:detail:5' => $rest], $source))->toHaveCount($violations);
})->with([
    'documented denial' => [gateRestDenial(), 'v1.5.10', 0],
    'already a 1.6 source' => [gateRestDenial(), 'v1.6.0', 1],
    'unrelated error: REST allows the read' => [['status' => 200, 'body' => ['data' => ['id' => 5]]], 'v1.5.10', 1],
    'unrelated error: REST fails differently' => [['status' => 500, 'body' => ['message' => 'Server Error']], 'v1.5.10', 1],
]);

it('refuses a masked GraphQL denial that now returns data, another message or another query field', function (string $label, array $after): void {
    $masked = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'items')]]];
    $rest = 'rest:'.substr($label, strlen('graphql:'));

    expect(compareGateFixture('anonymous', [$label => $masked, $rest => gateRestDenial()], [$label => $after, $rest => gateRestDenial()]))
        ->toHaveCount(1);
})->with([
    'data disclosed' => ['graphql:archive:list:en', ['status' => 200, 'body' => ['data' => ['items' => ['data' => [['id' => '5']], 'meta' => ['total' => 1]]]]]],
    'other message' => ['graphql:archive:list:en', ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Validation failed.', 'items')]]]],
    'not an items query' => ['graphql:collections', ['status' => 200, 'body' => ['errors' => [gateGraphqlError('This action is unauthorized for the collection.', 'items')]]]],
]);

it('accepts a null GraphQL item only for a filtered key while REST still answers 404', function (string $actor, int $restAfter, int $violations): void {
    $before = [
        'graphql:newsroom:detail:2' => ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'item')], 'data' => ['item' => null]]],
        'rest:newsroom:detail:2' => ['status' => 404, 'body' => ['message' => '']],
    ];
    $after = [
        'graphql:newsroom:detail:2' => ['status' => 200, 'body' => ['data' => ['item' => null]]],
        'rest:newsroom:detail:2' => ['status' => $restAfter, 'body' => $restAfter === 404 ? ['message' => ''] : ['data' => ['id' => 2]]],
    ];

    expect(compareGateFixture($actor, $before, $after))->toHaveCount($violations);
})->with([
    'filtered in both releases' => ['key:filtered', 404, 0],
    'readable after the upgrade' => ['key:filtered', 200, 2],
    'unrelated actor loses its error' => ['user:reader', 404, 1],
]);

it('reports any MCP tool outcome an MCP-scoped key loses or gains', function (array $before, array $after, int $violations): void {
    ob_start();

    try {
        $result = compareGateResponses([], [], ['key:mcp-channel' => $before], ['key:mcp-channel' => $after], 'v1.5.10');
    } finally {
        ob_end_clean();
    }

    expect($result)->toHaveCount($violations);
})->with([
    'same outcomes' => [['mcp:get_item' => false, 'mcp:list_collections' => true], ['mcp:get_item' => false, 'mcp:list_collections' => true], 0],
    'gained a tool' => [['mcp:get_item' => false], ['mcp:get_item' => true], 1],
    'lost a tool' => [['mcp:list_collections' => true], ['mcp:list_collections' => false], 1],
]);

it('accepts the MCP door refusal only for the documented key whose owner cannot use AI in either release', function (bool $ownerCanUseAiAfter, bool $stillAnswers, int $violations): void {
    $owner = ['session:can-use-ai' => false];
    $before = ['key:mcp-only' => ['mcp:list_collections' => true, 'mcp:get_item' => false], 'user:reader' => $owner];
    $after = ['key:mcp-only' => ['mcp:list_collections' => false, 'mcp:get_item' => $stillAnswers], 'user:reader' => ['session:can-use-ai' => $ownerCanUseAiAfter]];
    ob_start();

    try {
        $result = compareGateResponses([], [], $before, $after, 'v1.5.10');
    } finally {
        ob_end_clean();
    }

    expect($result)->toHaveCount($violations);
})->with([
    'refused at the door' => [false, false, 0],
    'owner can use AI after the upgrade' => [true, false, 2],
    'another tool still answers' => [false, true, 2],
]);
