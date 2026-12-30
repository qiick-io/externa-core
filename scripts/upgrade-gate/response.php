<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dispatch through the release's real HTTP middleware in-process. Each probe
 * rolls back writes, usage timestamps, and audit entries unless the probe is
 * completing verification for a disposable fixture account.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>|null  $payload
 * @return array{status: int, body: mixed}
 */
function gateRequest(Kernel $kernel, string $method, string $path, string $ip, ?string $token, ?int $userId, array $headers = [], ?array $payload = null, bool $shouldPersist = false): array
{
    Auth::forgetGuards();
    Auth::shouldUse('web');

    if ($userId !== null) {
        Auth::guard('web')->setUser(User::query()->findOrFail($userId));
    }

    $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $ip, ...$headers];

    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }

    if ($payload !== null) {
        $server['CONTENT_TYPE'] = 'application/json';
    }

    $request = Request::createFromBase(SymfonyRequest::create('http://localhost'.$path, $method, server: $server,
        content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR)));
    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        $response = $kernel->handle($request);
        $content = $response->getContent();

        if ($response instanceof BinaryFileResponse) {
            $content = file_get_contents($response->getFile()->getPathname());
        } elseif ($response instanceof StreamedResponse) {
            ob_start();

            try {
                $response->sendContent();
                $content = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        }

        $content = (string) $content;
        $body = $content === '' ? null : (
            str_contains((string) $response->headers->get('content-type'), 'json')
                ? json_decode($content, true, flags: JSON_THROW_ON_ERROR)
                : ['bodySha256' => hash('sha256', $content)]
        );
        $kernel->terminate($request, $response);

        if ($shouldPersist && $response->getStatusCode() < 400) {
            DB::commit();
        }

        return ['status' => $response->getStatusCode(), 'body' => $body];
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }

        Auth::forgetGuards();
    }
}

/**
 * @param  array{users: array<string, int>, collections: array<string, list<int>>, files: array<string, int>, keys: array<string, string>}  $fixture
 * @return array{array<string, array<string, mixed>>, array<string, array<string, bool>>}
 */
function captureGateResponses(Kernel $kernel, array $fixture, string $sourceTag = ''): array
{
    $actors = ['anonymous' => ['user' => null, 'token' => null]];

    foreach (DB::table('users')->whereNull('deleted_at')->orderBy('id')->pluck('id') as $userId) {
        $name = array_search($userId, $fixture['users'], false);
        $actors['user:'.($name === false ? $userId : $name)] = ['user' => (int) $userId, 'token' => null];
    }

    foreach ($fixture['keys'] as $name => $token) {
        $actors['key:'.$name] = ['user' => null, 'token' => $token];
    }

    $requests = ['rest:collections' => ['GET', '/api/v1/collections', null, 'en']];
    $requests['graphql:collections'] = ['POST', '/api/graphql', ['query' => '{ collections { id name slug } }'], 'en'];
    $requests['rest:files'] = ['GET', '/api/v1/files', null, 'en'];

    foreach ($fixture['collections'] as $slug => $items) {
        $path = '/api/v1/collections/'.$slug;
        $requests["rest:{$slug}"] = ['GET', $path, null, 'en'];

        foreach (['en', 'it', 'de-DE'] as $locale) {
            $requests["rest:{$slug}:list:{$locale}"] = ['GET', $path.'/items?locale='.$locale, null, $locale];
            $requests["graphql:{$slug}:list:{$locale}"] = ['POST', '/api/graphql?locale='.$locale, [
                'query' => '{ items(collection: "'.$slug.'") { data { id data } meta { total } } }',
            ], $locale];
        }

        foreach ($items as $item) {
            $requests["rest:{$slug}:detail:{$item}"] = ['GET', $path.'/items/'.$item, null, 'en'];
            $requests["graphql:{$slug}:detail:{$item}"] = ['POST', '/api/graphql', [
                'query' => '{ item(collection: "'.$slug.'", id: "'.$item.'") { id data } }',
            ], 'en'];
        }
    }

    foreach ($fixture['files'] as $access => $fileId) {
        $requests["rest:file:{$access}"] = ['GET', "/api/v1/files/{$fileId}", null, 'en'];
        $requests["rest:content:{$access}"] = ['GET', "/api/v1/files/{$fileId}/content", null, 'en'];
    }

    $responses = $permissions = [];
    $actorNumber = 0;
    $permissionNames = DB::table('permissions')->where('guard_name', 'web')->orderBy('name')->pluck('name')->all();
    // This route only exists in the probe process. Use each release's normal
    // web middleware so the session matrix includes organisation selection.
    Route::get('/__release-upgrade-gate/session', static function (Request $request) use ($permissionNames) {
        $actorGate = Gate::forUser($request->user());

        return response()->json([
            'permissions' => array_combine($permissionNames, array_map($actorGate->allows(...), $permissionNames)),
            'isAdmin' => $request->user()->hasAnyRole(['admin', 'super-admin']),
        ]);
    })->middleware(['web', 'auth']);

    foreach ($actors as $name => $actor) {
        $actorNumber++;
        $actorResponses = [];
        $matrix = [];

        if ($actor['user'] !== null) {
            $session = gateRequest($kernel, 'GET', '/__release-upgrade-gate/session',
                "127.23.0.{$actorNumber}", null, $actor['user']);

            foreach ($permissionNames as $permission) {
                $matrix['session:'.$permission] = ($session['body']['permissions'][$permission] ?? false) === true;
            }
            $matrix['session:administrator'] = ($session['body']['isAdmin'] ?? false) === true;

            $sessionPaths = ['/dashboard', '/collections'];
            $collectionIds = DB::table('collections')->whereIn('slug', array_keys($fixture['collections']))->pluck('id', 'slug');

            foreach ($fixture['collections'] as $slug => $items) {
                $path = '/collections/'.$collectionIds[$slug].'/items';
                $sessionPaths[] = $path;

                foreach ($items as $item) {
                    $sessionPaths[] = "{$path}/{$item}";
                }
            }

            foreach ($fixture['files'] as $file) {
                $sessionPaths[] = "/files/{$file}/download";
            }

            foreach ($sessionPaths as $path) {
                // Downloads use a browser navigation, which does not send an Inertia header.
                $headers = str_ends_with($path, '/download') ? [] : ['HTTP_X_INERTIA' => 'true'];
                $result = gateRequest($kernel, 'GET', $path, "127.23.0.{$actorNumber}", null, $actor['user'], $headers);
                $matrix['session:'.$path] = gateAllows($result);
                $actorResponses['session:'.$path] = $result;
            }
        }

        foreach ($requests as $label => [$method, $path, $payload, $locale]) {
            $response = gateRequest($kernel, $method, $path, "127.21.0.{$actorNumber}", $actor['token'], $actor['user'],
                ['HTTP_ACCEPT_LANGUAGE' => $locale], $payload);
            $actorResponses[$label] = $response;
            $isAllowed = gateAllows($response);
            $matrix[$label] = $isAllowed;

            if ($isAllowed && is_array($response['body'])) {
                $matrix += gateVisibleFields($label, $response['body']);
            }
        }

        if ($actor['token'] !== null) {
            $item = $fixture['collections']['newsroom'][0];
            $path = '/api/v1/collections/newsroom/items';
            $values = ['title' => 'Temporary upgrade verification', 'status' => 'held'];

            foreach ([
                'rest:create-nonmatching' => ['POST', $path, ['data' => $values]],
                'rest:update-nonmatching' => ['PATCH', "{$path}/{$item}", ['data' => $values]],
                'rest:delete' => ['DELETE', "{$path}/{$item}", null],
                'graphql:create-nonmatching' => ['POST', '/api/graphql', [
                    'query' => 'mutation Create($values: JSON!) { createItem(collection: "newsroom", data: $values) { id } }',
                    'variables' => ['values' => $values],
                ]],
            ] as $label => [$method, $target, $payload]) {
                $response = gateRequest($kernel, $method, $target, "127.22.0.{$actorNumber}", $actor['token'], null, payload: $payload);
                $matrix[$label] = gateAllows($response);
            }
        }

        // Channel scopes and the current MCP tool set date from 1.5.0; older releases had neither.
        if ($actor['token'] !== null && version_compare(ltrim($sourceTag, 'v'), GATE_MCP_PARITY_FROM, '>=')) {
            $actorResponses += gateMcpResponses($kernel, $actor['token'], $fixture, "127.24.0.{$actorNumber}");
        }

        $responses[$name] = $actorResponses;
        $permissions[$name] = $matrix;
    }

    return [$responses, $permissions];
}

const GATE_MCP_PARITY_FROM = '1.5.0';

/**
 * Probe MCP discovery, every tool and every resource with the released and the upgraded code.
 * Writes roll back with the probe. `mcp:` labels hold a comparable outcome: the HTTP admission
 * status and error code, a JSON-RPC error code, a tool error, or success with the record ids a
 * read returned (wording and payload shape may change between releases). `mcpraw:` labels keep
 * the full response as evidence and are not compared.
 *
 * @param  array{users: array<string, int>, collections: array<string, list<int>>, files: array<string, int>, keys: array<string, string>}  $fixture
 * @return array<string, array{status: int, body: mixed}>
 */
function gateMcpResponses(Kernel $kernel, string $token, array $fixture, string $ip): array
{
    config([
        'ai.mcp.enabled' => true, 'ai.mcp.write_enabled' => true, 'ai.mcp.rate_limit_per_minute' => 10000,
        'ai.mcp.auth_failures_per_minute' => 10000, 'ai.tools.enabled' => true, 'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollectionItems', 'ManageCollections', 'ManageFiles'],
        // Writes run directly, so an executed write and a pending approval stay distinguishable below.
        'ai.tools.allow' => [], 'ai.tools.deny' => [], 'ai.mcp.write_requires_approval' => false,
    ]);
    $collection = (int) DB::table('collections')->where('slug', 'newsroom')->value('id');
    $fieldIds = DB::table('collections_fields')->where('collection_id', $collection)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    $statusField = (int) DB::table('collections_fields')->where('collection_id', $collection)->where('name', 'status')->value('id');
    // Item writes target the two-field `translation` desk, whose ready item carries a draft.
    $desk = (int) DB::table('collections')->where('slug', 'translation')->value('id');
    $deskItem = $fixture['collections']['translation'][0];
    $item = $fixture['collections']['newsroom'][0];
    $file = $fixture['files']['public'];
    $probes = [
        'tools/list' => ['tools/list', [], false],
        'resources/list' => ['resources/list', [], false],
        'resources/templates/list' => ['resources/templates/list', [], false],
        'resource:collections' => ['resources/read', ['uri' => 'externa://collections'], true],
        'resource:schema' => ['resources/read', ['uri' => 'externa://collections/newsroom/schema'], true],
        'resource:item' => ['resources/read', ['uri' => "externa://items/newsroom/{$item}"], true],
        'resource:file' => ['resources/read', ['uri' => "externa://files/{$file}"], true],
    ];

    foreach ([
        'list_collections' => [[], true],
        'describe_collection' => [['collection_id' => $collection], true],
        'list_items' => [['collection_id' => $collection, 'filter_json' => '{"status":"ready"}'], true],
        'get_item' => [['item_id' => $item], true],
        'search' => [['collection_id' => $collection, 'query' => 'Editorial'], true],
        'list_files' => [[], true],
        'get_file' => [['file_id' => $file], true],
        'create_item' => [['collection_id' => $desk, 'data_json' => '{"title":{"en":"Gate probe"},"status":"ready"}'], false],
        'update_item' => [['item_id' => $deskItem, 'data_json' => '{"title":{"en":"Gate probe"}}'], false],
        'publish_item' => [['item_id' => $deskItem], false],
        'create_collection' => [['name' => 'Gate probe', 'slug' => 'gate-probe'], false],
        'create_field' => [['collection_id' => $collection, 'name' => 'gate_probe', 'type' => 'string'], false],
        'update_field' => [['field_id' => $statusField, 'settings_json' => '{"label":"Status"}'], false],
        'reorder_fields' => [['collection_id' => $collection, 'field_ids' => $fieldIds], false],
        'move_file' => [['file_id' => $file, 'target_parent_id' => 0], false],
        'tag_file' => [['file_id' => $file, 'tags_json' => '["gate"]'], false],
    ] as $tool => [$arguments, $isRead]) {
        $probes["tool:{$tool}"] = ['tools/call', ['name' => $tool, 'arguments' => $arguments], $isRead];
    }

    $responses = [];

    foreach ($probes as $label => [$method, $params, $isRead]) {
        $response = gateMcpAllPages(gateMcpCall($kernel, $ip, $token, $method, $params), $method,
            fn (string $cursor): array => gateMcpCall($kernel, $ip, $token, $method, ['cursor' => $cursor]));
        $responses["mcp:{$label}"] = ['status' => $response['status'], 'body' => ['outcome' => gateMcpOutcome($response, $isRead)]];
        $responses["mcpraw:{$label}"] = $response;
    }

    return $responses;
}

/**
 * Discovery is paginated: follow every cursor so no entry hides on a later page. A page that
 * fails or never ends stops the gate instead of comparing a partial list.
 *
 * @param  array{status: int, body: mixed}  $response
 * @param  callable(string): array{status: int, body: mixed}  $nextPage
 * @return array{status: int, body: mixed}
 */
function gateMcpAllPages(array $response, string $method, callable $nextPage): array
{
    $listKey = ['tools/list' => 'tools', 'resources/list' => 'resources', 'resources/templates/list' => 'resourceTemplates'][$method] ?? null;

    for ($page = 1; $listKey !== null && is_string($response['body']['result']['nextCursor'] ?? null); $page++) {
        throw_if($page > 50, RuntimeException::class, "MCP {$method} did not finish paginating.");
        $next = $nextPage($response['body']['result']['nextCursor']);
        $entries = $next['status'] === 200 ? ($next['body']['result'][$listKey] ?? null) : null;
        throw_unless(is_array($entries), RuntimeException::class, "MCP {$method} page {$page} failed.");
        $response['body']['result'][$listKey] = [...$response['body']['result'][$listKey], ...$entries];
        $response['body']['result']['nextCursor'] = $next['body']['result']['nextCursor'] ?? null;
    }

    return $response;
}

/**
 * @param  array<string, mixed>  $params
 * @return array{status: int, body: mixed}
 */
function gateMcpCall(Kernel $kernel, string $ip, string $token, string $method, array $params): array
{
    // The probe shares one array cache: reset the per-key MCP limiter so each call is judged on access.
    Cache::flush();

    return gateRequest($kernel, 'POST', '/mcp', $ip, $token, null, [
        'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'HTTP_MCP_METHOD' => $method, 'HTTP_MCP_NAME' => $params['name'] ?? $params['uri'] ?? '',
    ], ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [...$params, '_meta' => [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass,
        'io.modelcontextprotocol/clientInfo' => ['name' => 'upgrade-gate', 'version' => '1.0.0'],
    ]]]);
}

/**
 * Discovery compares every entry with the URI or URI template clients use. Reads compare the
 * whole decoded payload, so a field newly disclosed inside an already visible record differs.
 * Writes compare the structured status, so a pending approval is not an executed write.
 *
 * @param  array{status: int, body: mixed}  $response
 */
function gateMcpOutcome(array $response, bool $isRead): string
{
    $body = is_array($response['body']) ? $response['body'] : [];

    if ($response['status'] !== 200) {
        return "http:{$response['status']}:".(is_string($body['error'] ?? null) ? $body['error'] : '');
    }

    if (isset($body['error'])) {
        return 'rpc:'.($body['error']['code'] ?? '');
    }

    $result = $body['result'] ?? null;

    if (! is_array($result)) {
        return 'invalid';
    }

    if (($result['isError'] ?? false) === true) {
        return 'tool-error';
    }

    foreach (['tools' => null, 'resources' => 'uri', 'resourceTemplates' => 'uriTemplate'] as $listKey => $address) {
        if (isset($result[$listKey])) {
            $entries = array_map(
                static fn (array $entry): string => $entry['name'].($address === null ? '' : '='.($entry[$address] ?? '')),
                $result[$listKey],
            );
            sort($entries);

            return 'ok:'.implode(',', $entries);
        }
    }

    $payloads = array_map(
        static fn (array $content): mixed => json_decode((string) ($content['text'] ?? ''), true) ?? ($content['text'] ?? null),
        [...($result['content'] ?? []), ...($result['contents'] ?? [])],
    );

    if (! $isRead) {
        $status = $result['structuredContent']['status'] ?? ($payloads[0]['status'] ?? null);

        return 'ok:status='.(is_string($status) ? $status : '');
    }

    return 'ok:'.json_encode(canonicalGateResponse($payloads), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** @param array{status: int, body: mixed} $response */
function gateAllows(array $response): bool
{
    $data = $response['body']['data'] ?? null;

    return $response['status'] >= 200 && $response['status'] < 300
        && ! isset($response['body']['errors'])
        && (! is_array($data) || ! array_key_exists('item', $data) || $data['item'] !== null);
}

/**
 * Track visible fields by record ID instead of array index so a filtered list
 * can shrink without masking a newly disclosed row or value.
 *
 * @param  array<mixed>  $value
 * @return array<string, true>
 */
function gateVisibleFields(string $prefix, array $value): array
{
    $visible = [];

    foreach ($value as $key => $child) {
        if (in_array((string) $key, ['meta', 'links'], true)) {
            continue;
        }

        $segment = is_int($key) && is_array($child) && isset($child['id']) ? 'id='.$child['id'] : (string) $key;
        $path = "{$prefix}/{$segment}";

        if (is_array($child)) {
            $visible += gateVisibleFields($path, $child);
        } elseif ($child !== null) {
            $visible[$path] = true;
        }
    }

    return $visible;
}

/**
 * Compare the decoded payloads and matrix independently. UPGRADING.md documents
 * filter intersections and checked proposed values; only the named fixture keys
 * with that role can narrow under that contract.
 *
 * @param  array<string, array<string, mixed>>  $before
 * @param  array<string, array<string, mixed>>  $after
 * @param  array<string, array<string, bool>>  $permissionsBefore
 * @param  array<string, array<string, bool>>  $permissionsAfter
 * @return list<string>
 */
function compareGateResponses(array $before, array $after, array $permissionsBefore, array $permissionsAfter, string $sourceTag): array
{
    $violations = [];
    $allowlist = require __DIR__.'/intended-differences.php';
    $sourceVersion = ltrim($sourceTag, 'v');

    foreach (array_keys(array_diff_key($permissionsAfter, $permissionsBefore)) as $actor) {
        $violations[] = "Unexpected actor {$actor} in upgraded permission matrix.";
    }

    foreach ($permissionsBefore as $actor => $permissions) {
        $current = $permissionsAfter[$actor] ?? [];
        $gained = $lost = [];

        foreach (array_keys($permissions + $current) as $ability) {
            if (! ($permissions[$ability] ?? false) && ($current[$ability] ?? false)) {
                $gained[] = $ability;
            }

            if (($permissions[$ability] ?? false) && ! ($current[$ability] ?? false)) {
                $lost[] = $ability;
            }
        }

        foreach ($gained as $ability) {
            $documented = $allowlist['session'][$ability] ?? null;

            if ($documented !== null && version_compare($sourceVersion, $documented[0], '<')
                && ($permissions['session:administrator'] ?? false) && ($current['session:administrator'] ?? false)) {
                printf("DOCUMENTED GAIN %s %s %s\n", $actor, $ability, $documented[1]);

                continue;
            }

            $introducedField = gateItemFieldNote($ability, $sourceVersion, $permissions, $allowlist);

            if ($introducedField !== null) {
                printf("DOCUMENTED FIELD %s %s %s\n", $actor, $ability, $introducedField);

                continue;
            }

            $violations[] = "{$actor} gained {$ability}.";
        }

        foreach ($lost as $ability) {
            printf("NARROWED %s %s\n", $actor, $ability);
        }
    }

    foreach ($before as $actor => $responses) {
        foreach ($responses as $label => $response) {
            $current = $after[$actor][$label] ?? null;

            if (str_starts_with($label, 'session:') || str_starts_with($label, 'mcpraw:')) {
                continue;
            }

            if (canonicalGateResponse($response) === canonicalGateResponse($current)) {
                continue;
            }

            // MCP outcomes must match exactly; the only exception is #934's owner requirement.
            if (str_starts_with($label, 'mcp:')) {
                $doorNote = gateMcpDoorNote($actor, $label, $before[$actor], $after[$actor] ?? [], $permissionsBefore, $permissionsAfter, $sourceVersion, $allowlist);

                if ($doorNote !== null) {
                    printf("DOCUMENTED MCP DOOR %s %s %s\n", $actor, $label, $doorNote);
                } else {
                    $violations[] = "{$actor} MCP outcome changed for {$label} (".substr($response['body']['outcome'], 0, 300)
                        .' → '.substr($current['body']['outcome'] ?? 'missing', 0, 300).').';
                }

                continue;
            }

            $bearers = $allowlist['bearer'][$actor] ?? [];

            if (in_array($actor, ['key:ownerless-filtered', 'key:mcp-only'], true)
                && preg_match('/^rest:(?:files|(?:file|content):(?:public|private))$/D', $label) === 1) {
                $bearers = $allowlist['bearer']['files_scope'];
            }

            // An actor holds one entry, or a list of entries when its answer changed in more than one release.
            foreach (is_string($bearers[0] ?? null) ? [$bearers] : $bearers as $bearer) {
                if (version_compare($sourceVersion, $bearer[0], '<')
                    && canonicalGateResponse($response) === canonicalGateResponse($bearer[2])
                    && canonicalGateResponse($current) === canonicalGateResponse($bearer[3])) {
                    printf("DOCUMENTED API %s %s %s\n", $actor, $label, $bearer[1]);

                    continue 2;
                }
            }

            $documentedChange = gateDocumentedResponseChange($actor, $label, $response, $current,
                $before[$actor], $after[$actor] ?? [], $sourceVersion, $allowlist);

            if ($documentedChange !== null) {
                printf("DOCUMENTED API %s %s %s\n", $actor, $label, $documentedChange);

                continue;
            }

            $documentedAdditions = [];

            if (is_array($current)) {
                [$current, $documentedAdditions] = removeDocumentedItemAdditions($label, $response, $current, $sourceVersion, $allowlist);
            }

            $filterNote = $allowlist['filter_intersection'];
            $isFiltered = version_compare($sourceVersion, $filterNote[0], '<')
                && in_array($actor, ['key:filtered', 'key:ownerless-filtered'], true)
                && str_contains($label, ':newsroom:');

            if (canonicalGateResponse($response) === canonicalGateResponse($current)
                || ($isFiltered && is_array($current) && isDocumentedFilterNarrowing($label, $response, $current))) {
                foreach ($documentedAdditions as $addition) {
                    printf("DOCUMENTED API FIELD %s %s %s\n", $actor, $label, $addition);
                }

                if (canonicalGateResponse($response) !== canonicalGateResponse($current)) {
                    printf("DOCUMENTED API FILTER %s %s %s\n", $actor, $label, $filterNote[1]);
                }

                continue;
            }

            $violations[] = "{$actor} response changed for {$label} ({$response['status']} → ".($current['status'] ?? 'missing').').';
        }
    }

    return $violations;
}

/**
 * #934 changed two MCP door refusals. A key owner must hold can-use-ai: accept that refusal only
 * for the named fixture key, when its owner lacks the permission in both releases and the door
 * names that exact reason. MCP access is checked before the IP allowlist: accept only the named
 * key whose exact IP refusal became the exact public-API-only refusal.
 *
 * @param  array<string, array{status: int, body: mixed}>  $actorBefore
 * @param  array<string, array{status: int, body: mixed}>  $actorAfter
 * @param  array<string, array<string, bool>>  $permissionsBefore
 * @param  array<string, array<string, bool>>  $permissionsAfter
 * @param  array<string, mixed>  $allowlist
 */
function gateMcpDoorNote(string $actor, string $label, array $actorBefore, array $actorAfter, array $permissionsBefore,
    array $permissionsAfter, string $sourceVersion, array $allowlist): ?string
{
    $rawLabel = 'mcpraw:'.substr($label, strlen('mcp:'));
    $raw = $actorAfter[$rawLabel] ?? null;
    [$orderVersion, $orderNote, $orderActors, $orderBefore, $orderAfter] = $allowlist['mcp_refusal_order'];

    if (in_array($actor, $orderActors, true) && version_compare($sourceVersion, $orderVersion, '<')
        && canonicalGateResponse($actorBefore[$rawLabel] ?? null) === canonicalGateResponse($orderBefore)
        && canonicalGateResponse($raw) === canonicalGateResponse($orderAfter)) {
        return $orderNote;
    }

    [$version, $note, $owners, $refusal] = $allowlist['mcp_owner_requires_ai'];
    $owner = $owners[$actor] ?? null;

    return $owner !== null && version_compare($sourceVersion, $version, '<')
        && ($permissionsBefore[$owner]['session:can-use-ai'] ?? true) === false
        && ($permissionsAfter[$owner]['session:can-use-ai'] ?? true) === false
        && is_array($raw) && canonicalGateResponse($raw) === canonicalGateResponse($refusal)
        ? $note : null;
}

/**
 * #910: 1.5.x masked GraphQL `items` / `item` denials as an internal error. Accept only that swap,
 * and only with proof it was the same denial: the actor's REST twin answers the same 403 (policy
 * or missing scope) in both releases. A filtered key's held `newsroom` row may instead become a bare null item,
 * while REST answers 404 in both releases. Anything else stays a violation.
 *
 * @param  array{status: int, body: mixed}  $before
 * @param  array{status: int, body: mixed}|null  $after
 * @param  array<string, array{status: int, body: mixed}>  $actorBefore
 * @param  array<string, array{status: int, body: mixed}>  $actorAfter
 * @param  array<string, mixed>  $allowlist
 */
function gateDocumentedResponseChange(string $actor, string $label, array $before, ?array $after,
    array $actorBefore, array $actorAfter, string $sourceVersion, array $allowlist): ?string
{
    [$version, $note, $maskedMessage, $policyMessage, $restDenials] = $allowlist['graphql_denials'];
    $errors = $before['body']['errors'] ?? null;

    if (preg_match('/^graphql:([a-z-]+):(list|detail):[^:]+$/D', $label, $matches) !== 1
        || ! version_compare($sourceVersion, $version, '<')
        || $after === null || $before['status'] !== 200 || ! is_array($errors) || count($errors) !== 1
        || ($errors[0]['message'] ?? null) !== $maskedMessage
        || ($errors[0]['path'] ?? null) !== [$matches[2] === 'list' ? 'items' : 'item']) {
        return null;
    }

    $restLabel = 'rest:'.substr($label, strlen('graphql:'));
    $restBefore = $actorBefore[$restLabel] ?? null;
    $expected = $before;
    $expected['body']['errors'][0]['message'] = $policyMessage;

    if (canonicalGateResponse($after) === canonicalGateResponse($expected)
        && ($restBefore['status'] ?? null) === 403
        && in_array(canonicalGateResponse($restBefore['body'] ?? null), array_map(canonicalGateResponse(...), $restDenials), true)
        && canonicalGateResponse($restBefore) === canonicalGateResponse($actorAfter[$restLabel] ?? null)) {
        return $note;
    }

    $isFilteredItem = $matches[2] === 'detail' && $matches[1] === 'newsroom'
        && in_array($actor, ['key:filtered', 'key:ownerless-filtered'], true)
        && canonicalGateResponse($before['body']['data'] ?? null) === ['item' => null]
        && canonicalGateResponse($after) === ['body' => ['data' => ['item' => null]], 'status' => 200]
        && ($actorBefore[$restLabel]['status'] ?? null) === 404 && ($actorAfter[$restLabel]['status'] ?? null) === 404;

    return $isFilteredItem ? $note : null;
}

/**
 * Public metadata can only be added to an item identity the actor could already read.
 * The response comparison verifies the corresponding field value against the upgraded row.
 *
 * @param  array<string, bool>  $permissions
 * @param  array<string, mixed>  $allowlist
 */
function gateItemFieldNote(string $ability, string $sourceVersion, array $permissions, array $allowlist): ?string
{
    if (preg_match('~^(rest:[^/]+:(?:list|detail):[^/]+/data(?:/id=[0-9]+)?)/'
        .'(published_at|user_created_public_id|user_updated_public_id)$~D', $ability, $matches) !== 1
        || ! ($permissions[$matches[1].'/id'] ?? false)) {
        return null;
    }

    $entry = $allowlist[$matches[2] === 'published_at' ? 'published_at' : 'item_user_ids'];

    return version_compare($sourceVersion, $entry[0], '<') ? $entry[1] : null;
}

/**
 * Remove only documented fields newly added at the REST item envelope. Check
 * their values against the upgraded database and preserve user-authored data.
 *
 * @param  array{status: int, body: mixed}  $before
 * @param  array{status: int, body: mixed}  $after
 * @param  array<string, mixed>  $allowlist
 * @return array{array{status: int, body: mixed}, list<string>}
 */
function removeDocumentedItemAdditions(string $label, array $before, array $after, string $sourceVersion, array $allowlist): array
{
    if (preg_match('/^rest:[^:]+:(list|detail):[^:]+$/D', $label, $matches) !== 1
        || ! gateAllows($before) || ! gateAllows($after)) {
        return [$after, []];
    }

    $isList = $matches[1] === 'list';
    $items = $isList ? ($after['body']['data'] ?? []) : [$after['body']['data'] ?? []];
    $oldItems = $isList ? ($before['body']['data'] ?? []) : [$before['body']['data'] ?? []];
    $oldItemsById = array_column($oldItems, null, 'id');
    $documentedAdditions = [];

    foreach ($items as &$item) {
        $oldItem = $oldItemsById[$item['id'] ?? ''] ?? null;

        if ($oldItem === null) {
            continue;
        }

        if (version_compare($sourceVersion, $allowlist['published_at'][0], '<')
            && array_key_exists('published_at', $item) && ! array_key_exists('published_at', $oldItem)) {
            $publishedAt = DB::table('collections_items')->where('id', $item['id'])->value('published_at');
            $expected = $publishedAt === null ? null : Carbon::parse($publishedAt)->toIso8601String();

            if ($item['published_at'] === $expected) {
                unset($item['published_at']);
                $documentedAdditions['published_at'] = $allowlist['published_at'][1];
            }
        }

        foreach (['created', 'updated'] as $action) {
            $publicColumn = "user_{$action}_public_id";
            $legacyColumn = "user_{$action}_id";

            if (version_compare($sourceVersion, $allowlist['item_user_ids'][0], '<')
                && array_key_exists($publicColumn, $item) && ! array_key_exists($publicColumn, $oldItem)
                && array_key_exists($legacyColumn, $oldItem) && array_key_exists($legacyColumn, $item)
                && $oldItem[$legacyColumn] === $item[$legacyColumn]) {
                $userId = $item[$legacyColumn];
                $user = $userId === null ? null : DB::table('users')->where('id', $userId)->value('public_id');

                if ($user === $item[$publicColumn]) {
                    unset($item[$publicColumn]);
                    $documentedAdditions['item_user_ids'] = $allowlist['item_user_ids'][1];
                }
            }
        }
    }

    $after['body']['data'] = $isList ? $items : $items[0];

    return [$after, array_values($documentedAdditions)];
}

/**
 * Accept the removal of the held row only. A filter may not change surviving
 * row content or turn a successful list into an error.
 *
 * @param  array{status: int, body: mixed}  $before
 * @param  array{status: int, body: mixed}  $after
 */
function isDocumentedFilterNarrowing(string $label, array $before, array $after): bool
{
    $original = $before['body'];
    $current = $after['body'];
    $isGraphql = str_starts_with($label, 'graphql:');

    if (str_contains($label, ':detail:')) {
        $item = $isGraphql ? ($original['data']['item'] ?? null) : ($original['data'] ?? null);

        return gateAllows($before) && ($item['data']['status'] ?? null) === 'held'
            && ($after['status'] === 404 || ($after['status'] === 200 && ! gateAllows($after)));
    }

    if (! str_contains($label, ':list:') || ! gateAllows($before) || ! gateAllows($after)) {
        return false;
    }

    $originalList = $isGraphql ? $original['data']['items'] : $original;
    $currentList = $isGraphql ? $current['data']['items'] : $current;
    $originalRows = $originalList['data'] ?? [];
    $expectedRows = array_values(array_filter($originalRows, fn (array $row): bool => ($row['data']['status'] ?? null) !== 'held'));
    $expected = $original;

    if ($isGraphql) {
        $expected['data']['items']['data'] = $expectedRows;
        $expected['data']['items']['meta']['total'] = count($expectedRows);
    } else {
        $expected['data'] = $expectedRows;
        $expected['meta']['total'] = count($expectedRows);

        if (array_key_exists('to', $expected['meta'])) {
            $expected['meta']['to'] = count($expectedRows);
        }
    }

    return count($expectedRows) < count($originalRows)
        && ($currentList['meta']['total'] ?? null) === count($expectedRows)
        && canonicalGateResponse($expected) === canonicalGateResponse($current);
}

/** Sort JSON object keys while keeping array order and scalar types intact. */
function canonicalGateResponse(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(canonicalGateResponse(...), $value);
}
