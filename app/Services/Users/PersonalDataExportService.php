<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use stdClass;

/** Streams first-party data for the signed-in member, omitting credentials and other authors' content. */
final class PersonalDataExportService
{
    public function write(User $user): void
    {
        $profile = $user->only([
            'public_id', 'first_name', 'last_name', 'email', 'username', 'phone', 'locale', 'timezone',
            'is_active', 'created_at', 'updated_at', 'email_verified_at', 'last_login_at', 'last_login_ip',
            'two_factor_confirmed_at',
        ]);
        echo '{"profile":'.$this->encode($profile);

        $conversations = DB::table(config('ai.conversations.tables.conversations', 'agent_conversations'))
            ->where('participant_id', $user->id)->where('participant_type', $user->getMorphClass());

        $sections = [
            'linked_identities' => DB::table('user_identities')->where('user_id', $user->id)
                ->select('id', 'issuer', 'subject', 'created_at', 'last_login_at'),
            'passkeys' => DB::table('passkeys')->where('user_id', $user->id)
                ->select('id', 'name', 'created_at', 'last_used_at'),
            'chat_messages' => DB::table('chat_messages')->where('user_id', $user->id)
                ->select('id', 'chat_id', 'body', 'created_at', 'updated_at', 'deleted_at'),
            'chat_attachments' => DB::table('chat_attachments')->where('user_id', $user->id)
                ->select('id', 'message_id', 'original_name', 'mime_type', 'size', 'created_at', 'disk', 'path'),
            'ai_attachments' => DB::table('ai_chat_attachments')->where('user_id', $user->id)
                ->select('id', 'original_name', 'mime_type', 'size', 'created_at', 'disk', 'path'),
            'ai_conversations' => (clone $conversations)->select('id', 'title', 'created_at', 'updated_at'),
            'ai_messages' => DB::table(config('ai.conversations.tables.messages', 'agent_conversation_messages'))
                ->whereIn('conversation_id', (clone $conversations)->select('id'))
                ->select('id', 'conversation_id', 'role', 'content', 'created_at'),
            'notifications' => DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
                ->select('id', 'type', 'data', 'created_at', 'read_at'),
            'api_keys' => DB::table('api_keys')->where('owner_id', $user->id)
                ->select('id', 'uuid', 'name', 'scopes', 'last_used_at', 'last_used_ip', 'expires_at', 'revoked_at'),
            'sessions' => DB::connection(config('session.connection'))->table(config()->string('session.table'))
                ->where('user_id', $user->id)->select('id', 'ip_address', 'user_agent', 'last_activity'),
            'activity' => DB::table('activity_log')->where('causer_type', $user->getMorphClass())->where('causer_id', $user->id)
                ->select('id', 'log_name', 'event', 'properties', 'created_at'),
        ];

        foreach ($sections as $name => $query) {
            echo ','.$this->encode($name).':[';
            $separator = '';

            foreach ($query->lazyById() as $row) {
                if ($name === 'sessions') {
                    unset($row->id);
                }

                if ($name === 'activity') {
                    $properties = json_decode((string) $row->properties, true);
                    $row->properties = is_array($properties) ? array_intersect_key($properties, ['ip' => true, 'user_agent' => true]) : [];
                }

                echo $separator;
                if (in_array($name, ['chat_attachments', 'ai_attachments'], true)) {
                    $this->writeAttachment($row);
                } else {
                    echo $this->encode($row);
                }

                $separator = ',';
            }

            echo ']';
        }

        echo '}';
    }

    /** Encode owned attachment bytes incrementally so the export does not buffer the file. */
    private function writeAttachment(stdClass $row): void
    {
        $disk = Storage::disk($row->disk);
        $source = $disk->exists($row->path) ? $disk->readStream($row->path) : null;
        unset($row->disk, $row->path);

        if (! is_resource($source)) {
            $row->content_base64 = null;
            echo $this->encode($row);

            return;
        }

        $output = fopen('php://output', 'wb');
        if ($output === false) {
            fclose($source);

            return;
        }

        try {
            stream_filter_append($source, 'convert.base64-encode', STREAM_FILTER_READ);
            echo substr($this->encode($row), 0, -1).',"content_base64":"';
            stream_copy_to_stream($source, $output);
            echo '"}';
        } finally {
            fclose($source);
            fclose($output);
        }
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }
}
