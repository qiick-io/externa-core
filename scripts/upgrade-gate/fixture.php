<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Seed an editorial installation against the source release's actual schema.
 * The released 1.x schemas were single-organisation installations. The three
 * editorial desks model independent workspaces using collections and group ACLs.
 *
 * @return array{users: array<string, int>, collections: array<string, list<int>>, files: array<string, int>, keys: array<string, string>}
 */
const UPGRADE_GATE_PASSWORD = 'Upgrade smoke fixture 785!';
const UPGRADE_GATE_LONG_PASSWORD = 'Upgrade smoke fixture with a legacy passphrase that runs past seventy-two bytes 785!';

function seedUpgradeInstallation(): array
{
    $stamp = '2026-09-10 12:00:00';
    $timestamps = ['created_at' => $stamp, 'updated_at' => $stamp];
    $roles = DB::table('roles')->pluck('id', 'name')->all();
    $roles['editorial-filter'] = DB::table('roles')->insertGetId([
        'name' => 'editorial-filter', 'guard_name' => 'web', ...$timestamps,
    ]);
    $users = [];

    foreach ($roles as $name => $roleId) {
        $users[$name] = User::factory()->create([
            'first_name' => 'Release',
            'last_name' => ucfirst($name),
            'email' => "gate-{$name}@example.test",
            'email_verified_at' => $stamp,
            'password' => Hash::make(UPGRADE_GATE_PASSWORD),
            'is_active' => true,
        ])->getKey();
        DB::table('model_has_roles')->insert(['model_type' => User::class, 'model_id' => $users[$name], 'role_id' => $roleId]);
    }

    if (Schema::hasColumn('users', 'is_sso_auto_link_allowed')) {
        DB::table('users')->where('id', $users['admin'])->update(['is_sso_auto_link_allowed' => true]);
    }

    $users['unverified'] = User::factory()->unverified()->create(['email' => 'gate-unverified@example.test'])->getKey();
    // A legacy bcrypt password of 72 bytes or more: bcrypt kept only its first 72 bytes.
    $users['long-password'] = User::factory()->create([
        'email' => 'gate-long-password@example.test',
        'password' => Hash::make(UPGRADE_GATE_LONG_PASSWORD),
        'is_active' => true,
    ])->getKey();
    DB::table('model_has_roles')->insert(['model_type' => User::class, 'model_id' => $users['unverified'], 'role_id' => $roles['reader']]);

    $files = [];

    foreach (['public', 'private'] as $access) {
        $content = "Externa {$access} upgrade fixture\n";
        $path = "upgrade-gate/{$access}.txt";
        $disk = $access === 'private' && config('filesystems.disks.private_assets') ? 'private_assets' : 'assets';
        throw_unless(Storage::disk($disk)->put($path, $content), RuntimeException::class, "Could not write {$path}.");
        $file = [
            'uuid' => (string) Str::uuid(), 'type' => 'file', 'access' => $access,
            'name' => "{$access}.txt", 'path' => $path, 'disk' => $disk, 'storage_path' => $path,
            'hash' => hash('sha256', $content), 'size' => strlen($content), 'mime_type' => 'text/plain',
            'extension' => 'txt', ...$timestamps,
        ];

        if (Schema::hasColumn('files', 'effective_access')) {
            $file['effective_access'] = $access;
        }

        $files[$access] = DB::table('files')->insertGetId($file);
        $version = DB::table('file_versions')->insertGetId([
            'file_id' => $files[$access], ...array_intersect_key($file, array_flip([
                'disk', 'storage_path', 'hash', 'size', 'mime_type', 'created_at', 'updated_at',
            ])),
        ]);
        DB::table('files')->where('id', $files[$access])->update(['current_version_id' => $version]);
    }

    foreach ($roles as $name => $roleId) {
        foreach (['read', 'read_private', 'create', 'update', 'delete'] as $action) {
            DB::table('file_permissions')->insert([
                'role_id' => $roleId, 'action' => $action,
                'allowed' => $action === 'read' || in_array($name, ['super-admin', 'admin'], true),
                ...$timestamps,
            ]);
        }
    }

    $collections = [];

    foreach (['newsroom', 'translation', 'archive'] as $slug) {
        $readerRole = match ($slug) {
            'newsroom' => 'reader',
            'translation' => 'editorial-filter',
            'archive' => 'admin',
        };
        $group = DB::table('user_groups')->insertGetId(['name' => ucfirst($slug).' desk', ...$timestamps]);
        DB::table('user_group_role')->insert(['user_group_id' => $group, 'role_id' => $roles[$readerRole], ...$timestamps]);
        DB::table('user_group_user')->insert(['user_group_id' => $group, 'user_id' => $users[$readerRole], ...$timestamps]);
        $collection = DB::table('collections')->insertGetId([
            'name' => ucfirst($slug), 'slug' => $slug, 'description' => 'Release upgrade fixture',
            'versioning' => true, 'sort_order' => count($collections) + 1, ...$timestamps,
        ]);

        foreach ($roles as $name => $roleId) {
            foreach (['read', 'create', 'update', 'delete'] as $action) {
                $isEditorialRole = $slug === 'newsroom' && $name === 'editorial-filter';
                $rules = $isEditorialRole ? ['item_filter' => ['logic' => 'and', 'rules' => [
                    ['field' => 'status', 'operator' => 'equals', 'value' => 'ready'],
                ]]] : null;
                DB::table('collection_permissions')->insert([
                    'role_id' => $roleId, 'collection_id' => $collection, 'action' => $action,
                    'allowed' => in_array($name, ['admin', 'super-admin'], true) || $isEditorialRole
                        || ($action === 'read' && ($name === $readerRole || ($name === 'public' && $slug === 'newsroom'))),
                    'rules' => $rules === null ? null : json_encode($rules, JSON_THROW_ON_ERROR), ...$timestamps,
                ]);
            }
        }

        $items = [];

        foreach (['ready', 'held'] as $status) {
            $item = [
                'collection_id' => $collection, 'user_created_id' => $users[$readerRole],
                'user_updated_id' => $users['admin'], ...$timestamps,
            ];

            if (Schema::hasColumn('collections_items', 'published_at')) {
                $item['published_at'] = $stamp;
            }

            $items[$status] = DB::table('collections_items')->insertGetId($item);
        }

        $collections[$slug] = array_values($items);
        $fieldTypes = $slug === 'newsroom' ? FieldTypeEnum::cases() : [FieldTypeEnum::String];

        foreach ($fieldTypes as $position => $fieldType) {
            $isTranslated = $fieldType === FieldTypeEnum::String;
            $field = DB::table('collections_fields')->insertGetId([
                'collection_id' => $collection, 'name' => $isTranslated ? 'title' : $fieldType->value,
                'type' => $fieldType->value, 'translatable' => $isTranslated, 'sort_order' => $position + 1,
                'settings' => json_encode(['label' => ucfirst($fieldType->value)], JSON_THROW_ON_ERROR), ...$timestamps,
            ]);

            if ($fieldType->isNoData()) {
                continue;
            }

            foreach ($items as $status => $itemId) {
                $values = $isTranslated
                    ? ['en' => "Editorial {$status}", 'it' => "Redazione {$status}", 'de-DE' => "Redaktion {$status}"]
                    : ['' => upgradeFieldValue($fieldType, $files, $items['held'])];

                foreach ($values as $locale => $value) {
                    $entries = $fieldType->isArrayStorage() ? $value : [$value];

                    foreach ($entries as $position => $entry) {
                        DB::table('collections_items_values')->insert([
                            'field_id' => $field, 'item_id' => $itemId, 'locale' => $locale === '' ? null : $locale,
                            'position' => $position, 'value' => json_encode($entry, JSON_THROW_ON_ERROR), ...$timestamps,
                        ]);
                    }
                }
            }
        }

        $field = DB::table('collections_fields')->insertGetId([
            'collection_id' => $collection, 'name' => 'status', 'type' => 'string', ...$timestamps,
        ]);

        foreach ($items as $status => $itemId) {
            DB::table('collections_items_values')->insert([
                'field_id' => $field, 'item_id' => $itemId, 'value' => json_encode($status, JSON_THROW_ON_ERROR), ...$timestamps,
            ]);
        }

        // A pending draft gives the MCP publish probe something to promote.
        if ($slug === 'translation' && Schema::hasColumn('collections_items', 'draft_data')) {
            DB::table('collections_items')->where('id', $items['ready'])->update(['draft_data' => '{"status":"ready"}']);
        }
    }

    $keys = seedUpgradeKeys($roles, $users, $timestamps);
    seedUpgradeHistory($users, $collections['newsroom'][0], $timestamps);

    return compact('users', 'collections', 'files', 'keys');
}

/**
 * @param  array<string, int>  $files
 */
function upgradeFieldValue(FieldTypeEnum $fieldType, array $files, int $relatedItem): mixed
{
    return match ($fieldType->value) {
        'number', 'slider' => 42,
        'boolean' => true,
        'date' => '2026-09-10',
        'color' => '#123456',
        'wysiwyg' => '<p>Copy awaiting review</p>',
        'markdown' => '**Editorial** copy',
        'code' => 'return 42;',
        'hash' => hash('sha256', 'editorial copy'),
        'map' => ['lat' => 45.46, 'lng' => 9.19],
        'multiselect', 'checkbox_group', 'checkbox_group_tree', 'tag' => ['editorial', 'translation'],
        'image' => $files['public'],
        'files' => [$files['public'], $files['private']],
        'many_to_one' => $relatedItem,
        'one_to_many', 'many_to_many' => [$relatedItem],
        'm2a' => [['collection' => 'newsroom', 'item' => $relatedItem]],
        'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Editorial copy']]],
        default => 'Editorial copy',
    };
}

/**
 * Preserve real bearer credentials across the upgrade while storing only their
 * normal hashes in the application. Older versions only have their native scopes.
 *
 * @param  array<string, int>  $roles
 * @param  array<string, int>  $users
 * @param  array<string, string>  $timestamps
 * @return array<string, string>
 */
function seedUpgradeKeys(array $roles, array $users, array $timestamps): array
{
    $tokens = [];
    $hasUnifiedScopes = ! Schema::hasColumn('api_keys', 'read_only') && Schema::hasColumn('api_keys', 'scopes');

    foreach ([
        'ownerless' => ['admin', null, false, 'all'],
        'owned' => ['admin', 'admin', false, 'all'],
        'read-only' => ['reader', 'reader', true, 'read'],
        'filtered' => ['editorial-filter', 'admin', false, 'read'],
        'ownerless-filtered' => ['editorial-filter', null, true, 'none'],
        'mcp-only' => ['reader', 'reader', true, 'none'],
        // MCP tool parity: channel scopes only, and channel plus resource scopes, owned by an AI user.
        'mcp-channel' => ['admin', 'admin', false, 'none'],
        'mcp-resource' => ['admin', 'admin', false, 'all'],
        'unverified' => ['reader', 'unverified', true, 'read'],
        'revoked' => ['admin', 'admin', false, 'all'],
        'expired' => ['admin', 'admin', false, 'all'],
        'ip-restricted' => ['admin', 'admin', false, 'all'],
        'rotated' => ['admin', 'admin', false, 'all'],
    ] as $name => [$role, $owner, $isReadOnly, $fileScope]) {
        if (str_starts_with($name, 'mcp-') && ! Schema::hasColumn('api_keys', 'scopes')) {
            continue;
        }

        // The parity keys model 1.5.x resource scopes; earlier releases had no such key shape.
        if (in_array($name, ['mcp-channel', 'mcp-resource'], true) && ! $hasUnifiedScopes) {
            continue;
        }

        if ($name === 'rotated' && ! Schema::hasColumn('api_keys', 'previous_key_hash')) {
            continue;
        }

        $secret = ApiKey::generateSecret();
        $row = [
            'uuid' => (string) Str::uuid(), 'name' => "Gate {$name}", 'role_id' => $roles[$role],
            'key_prefix' => $secret['prefix'], 'key_hash' => $secret['hash'],
            'created_by' => $owner === null ? null : $users[$owner], 'rate_limit_per_minute' => 0, ...$timestamps,
        ];

        if (Schema::hasColumn('api_keys', 'owner_id')) {
            $row['owner_id'] = $row['created_by'];
        }

        if (Schema::hasColumn('api_keys', 'collection_slugs') && str_contains($name, 'filtered')) {
            $row['collection_slugs'] = '["newsroom"]';
        }

        if (Schema::hasColumn('api_keys', 'read_only')) {
            $row['read_only'] = $isReadOnly;
        }

        if (Schema::hasColumn('api_keys', 'files_scope')) {
            $row['files_scope'] = $fileScope;
        }

        if (Schema::hasColumn('api_keys', 'scopes')) {
            $scopes = $hasUnifiedScopes && ! in_array($name, ['mcp-only', 'mcp-channel'], true)
                ? [$isReadOnly ? 'collections:read' : 'collections:write']
                : ['mcp:read', 'mcp:write'];

            if ($hasUnifiedScopes && $fileScope !== 'none') {
                $scopes[] = $fileScope === 'read' ? 'files:read' : 'files:write';
            }

            if ($hasUnifiedScopes && $name === 'mcp-resource') {
                $scopes[] = 'mcp:write';
            }

            $row['scopes'] = json_encode($scopes, JSON_THROW_ON_ERROR);
        }

        if ($name === 'revoked' || $name === 'expired') {
            $row[$name === 'revoked' ? 'revoked_at' : 'expires_at'] = $timestamps['created_at'];
        }

        if ($name === 'ip-restricted') {
            $row['ip_allowlist'] = '["192.0.2.0/24"]';
        }

        if ($name === 'rotated') {
            $previous = str_starts_with($secret['plain'], 'ext_')
                ? ApiKey::generateSecretWithPrefix($secret['prefix'])['plain']
                : $secret['prefix'].Str::random(strlen($secret['plain']) - strlen($secret['prefix']));
            $row['previous_key_hash'] = hash('sha256', $previous);
            $row['previous_key_valid_until'] = now()->addDay()->toDateTimeString();
            $tokens['previous-rotated'] = $previous;
        }

        DB::table('api_keys')->insert($row);
        $tokens[$name] = $secret['plain'];
    }

    return $tokens;
}

/**
 * @param  array<string, int>  $users
 * @param  array<string, string>  $timestamps
 */
function seedUpgradeHistory(array $users, int $item, array $timestamps): void
{
    $projectSettings = [
        'content_locales' => ['en', 'it', 'de-DE'],
        'default_content_locale' => 'en',
        'fallback_content_locales' => ['en'],
        'webhook_url' => 'https://receiver.example.test/edited',
        'webhook_secret' => Crypt::encryptString('fixture-signing-value'),
    ];

    foreach ($projectSettings as $key => $value) {
        DB::table('settings')->insert([
            'scope' => 'project', 'group' => 'project', 'key' => $key,
            'value' => json_encode($value, JSON_THROW_ON_ERROR), ...$timestamps,
        ]);
    }

    DB::table('activity_log')->insert([
        'log_name' => 'editorial', 'description' => 'Approved newsroom copy', 'event' => 'updated',
        'subject_type' => 'App\\Models\\CollectionItem', 'subject_id' => $item,
        'causer_type' => User::class, 'causer_id' => $users['admin'],
        'properties' => '{"locale":"it"}', ...$timestamps,
    ]);

    foreach (['direct', 'group'] as $kind) {
        $chat = (string) Str::uuid();
        DB::table('chats')->insert(['id' => $chat, 'kind' => $kind, 'created_by_user_id' => $users['admin'], ...$timestamps]);

        foreach (['admin', 'reader'] as $name) {
            DB::table('chat_participants')->insert(['chat_id' => $chat, 'user_id' => $users[$name], 'source' => 'manual', ...$timestamps]);
            DB::table('chat_messages')->insert([
                'chat_id' => $chat, 'user_id' => $users[$name],
                'body' => "Editorial handoff from {$name}", ...$timestamps,
            ]);
        }
    }

    $conversation = (string) Str::uuid();
    $participant = Schema::hasColumn('agent_conversations', 'user_id')
        ? ['user_id' => $users['admin']]
        : ['participant_id' => $users['admin'], 'participant_type' => (new User)->getMorphClass()];
    DB::table('agent_conversations')->insert([
        'id' => $conversation, 'title' => 'Draft the editorial handoff', ...$participant, ...$timestamps,
    ]);
    $legacy = Schema::hasColumn('agent_conversation_messages', 'tool_calls');

    foreach (['user' => 'Summarize the desk handoff.', 'assistant' => 'The Italian edition is ready for review.'] as $role => $content) {
        $toolData = $legacy ? ['tool_calls' => '[]', 'tool_results' => '[]'] : ['steps' => '[]', 'status' => 'completed'];
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $conversation, 'agent' => 'Release fixture',
            'role' => $role, 'content' => $content, 'attachments' => '[]', 'usage' => '{}', 'meta' => '[]',
            ...$participant, ...$toolData, ...$timestamps,
        ]);
    }
}

/**
 * The group-boundary migration converts MySQL TIMESTAMP to UTC DATETIME.
 * Capture the source instant before losing the timezone conversion implicit
 * in TIMESTAMP. Compare its UTC representation field by field after upgrade.
 * If the conversion will not run, both reads already use the session time zone.
 *
 * @param  array<string, array{rows: array<string, array<string, string|null>>}>  $tables
 * @param  list<string>  $pendingMigrations
 * @return array<string, array<string, array<string, string|null>>>
 */
function snapshotGateGroupTimestampsUtc(array $tables, array $pendingMigrations): array
{
    if (DB::getDriverName() !== 'mysql'
        || ! in_array('2026_12_03_114004_enforce_access_group_boundaries', $pendingMigrations, true)) {
        return [];
    }

    $snapshot = [];
    $identities = [
        'user_groups' => ['id'],
        'user_group_user' => ['user_group_id', 'user_id'],
        'user_group_role' => ['user_group_id', 'role_id'],
    ];

    foreach ($identities as $table => $keys) {
        $columns = array_intersect(['created_at', 'updated_at', 'deleted_at'], array_keys(array_filter(
            array_column(Schema::getColumns($table), 'type_name', 'name'),
            fn (string $type): bool => $type === 'timestamp',
        )));

        foreach ($tables[$table]['rows'] as $rowKey => $original) {
            $query = DB::table($table)->where(array_intersect_key($original, array_flip($keys)));

            foreach ($columns as $column) {
                $query->selectRaw("UNIX_TIMESTAMP({$column}) AS {$column}");
            }

            if ($columns === []) {
                continue;
            }

            $instants = (array) $query->first();
            $snapshot[$table][$rowKey] = array_map(fn (mixed $timestamp): ?string => $timestamp === null
                ? null
                : gmdate('Y-m-d H:i:s', (int) $timestamp), $instants);
        }
    }

    return $snapshot;
}
