<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dispatch through the release's real HTTP middleware in-process. Each probe
 * rolls back writes, usage timestamps, and audit entries before the next one.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>|null  $payload
 * @return array{status: int, body: mixed}
 */
function gateRequest(Kernel $kernel, string $method, string $path, string $ip, ?string $token, ?int $userId, array $headers = [], ?array $payload = null): array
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

        return ['status' => $response->getStatusCode(), 'body' => $body];
    } finally {
        DB::rollBack($level);
        Auth::forgetGuards();
    }
}

/**
 * @param  array{users: array<string, int>, collections: array<string, list<int>>, files: array<string, int>, keys: array<string, string>}  $fixture
 * @return array{array<string, array<string, mixed>>, array<string, array<string, bool>>}
 */
function captureGateResponses(Kernel $kernel, array $fixture): array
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

        return response()->json(array_combine($permissionNames, array_map($actorGate->allows(...), $permissionNames)));
    })->middleware(['web', 'auth']);

    foreach ($actors as $name => $actor) {
        $actorNumber++;
        $actorResponses = [];
        $matrix = [];

        if ($actor['user'] !== null) {
            $session = gateRequest($kernel, 'GET', '/__release-upgrade-gate/session',
                "127.23.0.{$actorNumber}", null, $actor['user']);

            foreach ($permissionNames as $permission) {
                $matrix['session:'.$permission] = ($session['body'][$permission] ?? false) === true;
            }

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
                $result = gateRequest($kernel, 'GET', $path, "127.23.0.{$actorNumber}", null, $actor['user'], ['HTTP_X_INERTIA' => 'true']);
                $matrix['session:'.$path] = gateAllows($result);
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

        $responses[$name] = $actorResponses;
        $permissions[$name] = $matrix;
    }

    return [$responses, $permissions];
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
        if (in_array((string) $key, ['meta', 'links', 'user_created_public_id', 'user_updated_public_id'], true)) {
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
function compareGateResponses(array $before, array $after, array $permissionsBefore, array $permissionsAfter): array
{
    $violations = [];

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
            $violations[] = "{$actor} gained {$ability}.";
        }

        foreach ($lost as $ability) {
            printf("NARROWED %s %s\n", $actor, $ability);
        }
    }

    foreach ($before as $actor => $responses) {
        foreach ($responses as $label => $response) {
            $current = $after[$actor][$label] ?? null;

            if (canonicalGateResponse(normalizeGateResponse($response)) === canonicalGateResponse(normalizeGateResponse($current))) {
                continue;
            }

            $isFiltered = in_array($actor, ['key:filtered', 'key:ownerless-filtered'], true)
                && str_contains($label, ':newsroom:');

            if ($isFiltered && is_array($current) && isDocumentedFilterNarrowing($label, $response, $current)) {
                printf("DOCUMENTED 1.6 FILTER %s %s\n", $actor, $label);

                continue;
            }

            $violations[] = "{$actor} response changed for {$label} ({$response['status']} → ".($current['status'] ?? 'missing').').';
        }
    }

    return $violations;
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
    $original = normalizeGateResponse($before['body']);
    $current = normalizeGateResponse($after['body']);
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

/**
 * UPGRADING.md documents additive public IDs next to the retained bigint IDs.
 * The raw response in the evidence still carries both fields.
 */
function normalizeGateResponse(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    foreach (['created', 'updated'] as $action) {
        $publicColumn = "user_{$action}_public_id";
        $legacyColumn = "user_{$action}_id";

        if (array_key_exists($publicColumn, $value) && array_key_exists($legacyColumn, $value)) {
            $user = $value[$legacyColumn] === null ? null : DB::table('users')->where('id', $value[$legacyColumn])->value('public_id');

            if ($user === $value[$publicColumn]) {
                unset($value[$publicColumn]);
            }
        }
    }

    return array_map(normalizeGateResponse(...), $value);
}
