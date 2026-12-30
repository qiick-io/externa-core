<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Foreign key columns that lead no index on SQLite and PostgreSQL. */
    private const array FOREIGN_KEY_COLUMNS = [
        'ai_prompts' => ['created_by', 'updated_by'],
        'ai_sync_sources' => ['collection_id', 'user_id'],
        'api_keys' => ['created_by', 'owner_id', 'role_id'],
        'chat_attachment_uploads' => ['user_id'],
        'chat_attachments' => ['message_id', 'transferred_file_id'],
        'chat_messages' => ['forwarded_from_message_id', 'reply_to_id', 'user_id'],
        'chat_participants' => ['user_group_id', 'user_id'],
        'chat_reactions' => ['user_id'],
        'chats' => ['collection_id', 'created_by_user_id'],
        'collection_item_revisions' => ['user_id'],
        'collections_items' => ['reviewed_by', 'submitted_by', 'user_created_id', 'user_updated_id'],
        'file_favorites' => ['file_id'],
        'file_uploads' => ['parent_id'],
        'files' => ['current_version_id'],
        'oauth_access_tokens' => ['api_key_id'],
        'oauth_blocked_redirect_hosts' => ['created_by'],
        'pending_tool_calls' => ['api_key_id', 'requested_by', 'resolved_by'],
        'role_has_permissions' => ['role_id'],
    ];

    /** MySQL and MariaDB index a foreign key themselves, so only a missing index is added. A rerun continues. */
    public function up(): void
    {
        foreach (self::FOREIGN_KEY_COLUMNS as $tableName => $columns) {
            $leadingColumns = array_map(static fn (array $index): ?string => $index['columns'][0] ?? null, Schema::getIndexes($tableName));

            foreach (array_diff($columns, $leadingColumns) as $column) {
                Schema::table($tableName, static fn (Blueprint $table) => $table->index($column));
            }
        }
    }

    public function down(): void
    {
        foreach (self::FOREIGN_KEY_COLUMNS as $tableName => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasIndex($tableName, "{$tableName}_{$column}_index")) {
                    Schema::table($tableName, static fn (Blueprint $table) => $table->dropIndex([$column]));
                }
            }
        }
    }
};
