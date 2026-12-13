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

function gateMcpProbe(string $outcome, int $status = 200): array
{
    return ['status' => $status, 'body' => ['outcome' => $outcome]];
}

function compareGateMcp(array $before, array $after, array $permissionsBefore = [], array $permissionsAfter = []): array
{
    ob_start();

    try {
        return compareGateResponses(['key:mcp-only' => $before], ['key:mcp-only' => $after], $permissionsBefore, $permissionsAfter, 'v1.5.10');
    } finally {
        ob_end_clean();
    }
}

it('reports any changed MCP outcome, including a refusal that becomes a success', function (string $before, string $after, int $violations): void {
    expect(compareGateMcp(['mcp:tool:get_item' => gateMcpProbe($before)], ['mcp:tool:get_item' => gateMcpProbe($after)]))->toHaveCount($violations);
})->with([
    'same denial' => ['tool-error', 'tool-error', 0],
    'same rows' => ['ok:ids=1,2', 'ok:ids=1,2', 0],
    'gained the tool' => ['tool-error', 'ok:ids=1', 1],
    'lost the tool' => ['ok:ids=1', 'rpc:-32602', 1],
    'returns other rows' => ['ok:ids=1', 'ok:ids=1,2', 1],
]);

it('accepts the MCP door refusal only for the documented key, owner and exact reason', function (bool $ownerCanUseAiAfter, string $message, int $expected): void {
    $refused = ['status' => 401, 'body' => ['message' => $message, 'error' => 'invalid_token']];
    $owner = ['user:reader' => ['session:can-use-ai' => false]];
    $violations = compareGateMcp(
        ['mcp:tool:list_collections' => gateMcpProbe('ok:ids=1')],
        ['mcp:tool:list_collections' => gateMcpProbe('http:401:invalid_token', 401), 'mcpraw:tool:list_collections' => $refused],
        $owner, ['user:reader' => ['session:can-use-ai' => $ownerCanUseAiAfter]],
    );

    expect($violations)->toHaveCount($expected);
})->with([
    'documented refusal' => [false, 'The API key owner is not allowed to use MCP.', 0],
    // The owner's own gain is reported too.
    'owner can use AI after the upgrade' => [true, 'The API key owner is not allowed to use MCP.', 2],
    'another refusal reason' => [false, 'The API key has been revoked.', 1],
]);

it('refuses a GraphQL swap whose REST twin is a different but stable 403', function (): void {
    $masked = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('Internal server error', 'item')], 'data' => ['item' => null]]];
    $policy = ['status' => 200, 'body' => ['errors' => [gateGraphqlError('This action is unauthorized for the collection.', 'item')], 'data' => ['item' => null]]];
    $otherDenial = ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']];

    expect(compareGateFixture('anonymous',
        ['graphql:archive:detail:5' => $masked, 'rest:archive:detail:5' => $otherDenial],
        ['graphql:archive:detail:5' => $policy, 'rest:archive:detail:5' => $otherDenial]))->toHaveCount(1);
});

it('accepts the MCP IP refusal becoming the unknown-key answer only for the documented key and exact refusals', function (string $actor, int $afterStatus, string $afterMessage, string $afterError, int $expected): void {
    $ipRefusal = ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']];
    $afterRefusal = ['status' => $afterStatus, 'body' => ['message' => $afterMessage, 'error' => $afterError]];
    ob_start();

    try {
        $violations = compareGateResponses(
            [$actor => ['mcp:tool:get_item' => gateMcpProbe('http:403:ip_not_allowed', 403), 'mcpraw:tool:get_item' => $ipRefusal]],
            [$actor => ['mcp:tool:get_item' => gateMcpProbe("http:{$afterStatus}:{$afterError}", $afterStatus), 'mcpraw:tool:get_item' => $afterRefusal]],
            [], [], 'v1.5.10',
        );
    } finally {
        ob_end_clean();
    }

    expect($violations)->toHaveCount($expected);
})->with([
    'documented key' => ['key:ip-restricted', 401, 'The API key is not valid.', 'invalid_token', 0],
    'another key' => ['key:owned', 401, 'The API key is not valid.', 'invalid_token', 1],
    'another refusal' => ['key:ip-restricted', 401, 'The API key has been revoked.', 'invalid_token', 1],
    'the previous public-API-only refusal' => ['key:ip-restricted', 403, 'This API key is restricted to the public API.', 'insufficient_scope', 1],
]);

it('accepts the REST IP refusal becoming the unknown-key answer from each documented release only', function (string $source, array $before, int $expected): void {
    $after = ['status' => 401, 'body' => ['message' => 'The API key is not valid.', 'error' => 'invalid_token']];

    expect(compareGateFixture('key:ip-restricted', ['rest:collections' => $before], ['rest:collections' => $after], $source))
        ->toHaveCount($expected);
})->with([
    '1.4 bare 401' => ['v1.4.0', ['status' => 401, 'body' => ['message' => 'API key is not allowed from this IP address.']], 0],
    '1.5 ip_not_allowed' => ['v1.5.10', ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']], 0],
    '1.5 with the 1.4 body' => ['v1.5.10', ['status' => 401, 'body' => ['message' => 'API key is not allowed from this IP address.']], 1],
    'another earlier answer' => ['v1.5.10', ['status' => 200, 'body' => ['data' => []]], 1],
]);

function gateMcpResult(array $result): array
{
    return ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]];
}

it('follows every discovery page and fails closed on a broken one', function (): void {
    $pages = ['p2' => gateMcpResult(['tools' => [['name' => 'tag_file']]])];
    $first = gateMcpResult(['tools' => [['name' => 'get_item']], 'nextCursor' => 'p2']);

    expect(gateMcpOutcome(gateMcpAllPages($first, 'tools/list', fn (string $cursor): array => $pages[$cursor]), false))
        ->toBe('ok:get_item,tag_file')
        ->and(fn () => gateMcpAllPages($first, 'tools/list', fn (): array => ['status' => 500, 'body' => null]))
        ->toThrow(RuntimeException::class)
        ->and(fn () => gateMcpAllPages($first, 'tools/list', fn (): array => $first))
        ->toThrow(RuntimeException::class, 'did not finish paginating');
});

it('compares resource URIs and templates, not only their names', function (): void {
    $before = gateMcpOutcome(gateMcpResult(['resources' => [['name' => 'collections', 'uri' => 'externa://collections']]]), false);
    $after = gateMcpOutcome(gateMcpResult(['resources' => [['name' => 'collections', 'uri' => 'externa://all']]]), false);
    $template = gateMcpOutcome(gateMcpResult(['resourceTemplates' => [['name' => 'file', 'uriTemplate' => 'externa://files/{id}']]]), false);

    expect($before)->not->toBe($after)->and($template)->toBe('ok:file=externa://files/{id}');
});

it('catches a field newly disclosed inside an already visible record', function (): void {
    $read = fn (array $item): string => gateMcpOutcome(gateMcpResult(['content' => [['type' => 'text', 'text' => json_encode(['item' => $item])]]]), true);

    expect($read(['id' => 1, 'title' => 'Ready']))->toBe($read(['title' => 'Ready', 'id' => 1]))
        ->and($read(['id' => 1, 'title' => 'Ready', 'internal_note' => 'secret']))->not->toBe($read(['id' => 1, 'title' => 'Ready']));
});

it('tells an executed write from a pending approval', function (): void {
    $write = fn (string $status): string => gateMcpOutcome(gateMcpResult(['structuredContent' => ['status' => $status], 'content' => []]), false);

    expect($write('ok'))->toBe('ok:status=ok')->and($write('pending_approval'))->toBe('ok:status=pending_approval');
});
