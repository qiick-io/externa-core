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
    ],
    // Keys holding only the retired mcp:read / mcp:write scopes hold no resource scope.
    'channel_scopes' => [
        '1.6.0', 'UPGRADING.md "MCP access for API keys" (#934)',
        ['status' => 403, 'body' => ['message' => 'The API key holds no scopes.', 'error' => 'insufficient_scope']],
    ],
    'bearer' => [
        'key:ip-restricted' => [
            '1.5.0', 'CHANGELOG.md#150---2026-11-18 (#781)',
            ['status' => 401, 'body' => ['message' => 'API key is not allowed from this IP address.']],
            ['status' => 403, 'body' => ['message' => 'API key is not allowed from this IP address.', 'error' => 'ip_not_allowed']],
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
