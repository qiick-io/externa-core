<?php

declare(strict_types=1);

/**
 * Release notes that permit an exact wire change or an administrator-only
 * permission addition. Matchers also check the source version and observed values.
 */
return [
    'session' => [
        'session:can-submit-collections' => ['1.2.0', 'CHANGELOG.md#120---2026-10-18 (#48)'],
        'session:can-approve-collections' => ['1.2.0', 'CHANGELOG.md#120---2026-10-18 (#48)'],
        'session:ai.prompts.manage' => ['1.4.0', 'CHANGELOG.md#140---2026-11-10 (#434, #439)'],
        'session:deploy.trigger' => ['1.4.0', 'CHANGELOG.md#140---2026-11-10 (#434, #439)'],
        'session:ai.draft' => ['1.5.0', 'CHANGELOG.md#150---2026-11-18 (#210)'],
    ],
    'item_user_ids' => ['1.6.0', 'CHANGELOG.md#unreleased (#827)'],
    'filter_intersection' => ['1.6.0', 'CHANGELOG.md#unreleased (owned API key filter intersection)'],
    'published_at' => ['1.4.0', 'CHANGELOG.md#140---2026-11-10 (#224)'],
    // 1.5.x masked GraphQL policy denials and filtered-out items as an internal error.
    'graphql_denials' => [
        '1.6.0', 'CHANGELOG.md#unreleased (#910)',
        'Internal server error', 'This action is unauthorized for the collection.',
        // The REST twin must be one of these denials, unchanged across the upgrade.
        [
            ['message' => 'This action is unauthorized for the collection.'],
            ['message' => 'The API key lacks the collections:read scope.', 'error' => 'insufficient_scope', 'scope' => 'collections:read'],
        ],
    ],
    // 1.6 requires the key owner to hold can-use-ai for MCP, for every key; the fixture key's owner lacks it.
    'mcp_owner_requires_ai' => [
        '1.6.0', 'UPGRADING.md "MCP access for API keys" (#934)', ['key:mcp-only' => 'user:reader'],
        ['status' => 401, 'body' => ['message' => 'The API key owner is not allowed to use MCP.', 'error' => 'invalid_token']],
    ],
    // 1.6 checks the IP allowlist before the secret: a disallowed address gets the unknown-key answer, at every door.
    'mcp_refusal_order' => [
        '1.6.0', 'CHANGELOG.md#unreleased (a disallowed address is answered like an unknown key)', ['key:ip-restricted'],
        ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']],
        ['status' => 401, 'body' => ['message' => 'The API key is not valid.', 'error' => 'invalid_token']],
    ],
    'bearer' => [
        'key:ip-restricted' => [
            [
                '1.5.0', 'CHANGELOG.md#150---2026-11-18 (#781) and CHANGELOG.md#unreleased',
                ['status' => 401, 'body' => ['message' => 'API key is not allowed from this IP address.']],
                ['status' => 401, 'body' => ['message' => 'The API key is not valid.', 'error' => 'invalid_token']],
            ],
            [
                '1.6.0', 'CHANGELOG.md#unreleased (a disallowed address is answered like an unknown key)',
                ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']],
                ['status' => 401, 'body' => ['message' => 'The API key is not valid.', 'error' => 'invalid_token']],
            ],
        ],
        'key:expired' => [
            '1.5.0', 'CHANGELOG.md#150---2026-11-18 (#781)',
            ['status' => 401, 'body' => ['message' => 'Invalid or inactive API key.']],
            ['status' => 401, 'body' => ['message' => 'The API key has expired.', 'error' => 'invalid_token']],
        ],
        'key:revoked' => [
            '1.5.0', 'CHANGELOG.md#150---2026-11-18 (#781)',
            ['status' => 401, 'body' => ['message' => 'Invalid or inactive API key.']],
            ['status' => 401, 'body' => ['message' => 'The API key has been revoked.', 'error' => 'invalid_token']],
        ],
        'files_scope' => [
            '1.5.0', 'CHANGELOG.md#150---2026-11-18 (#781)',
            ['status' => 403, 'body' => ['message' => 'This action is unauthorized for files.']],
            ['status' => 403, 'body' => ['message' => 'The API key lacks the files:read scope.', 'error' => 'insufficient_scope', 'scope' => 'files:read']],
        ],
    ],
];
