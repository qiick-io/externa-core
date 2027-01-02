<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;
use App\Services\Auth\SignInIdentifierService;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Qiick\Oidc\Export\OidcExporter;
use stdClass;

/** Streams first-party data for the signed-in member, omitting credentials and other authors' content. */
final class PersonalDataExportService
{
    public function __construct(
        private readonly SignInIdentifierService $signInIdentifiers,
        private readonly OidcExporter $oidc,
    ) {}

    public function write(User $user): void
    {
        // Before the first byte: the other sections can take long to send.
        $failedSignIns = $this->failedSignIns($user);
        $oidc = $this->oidc->export((string) $user->id, $user->public_id);
        $profile = $user->only([
            'public_id', 'first_name', 'last_name', 'email', 'username', 'phone', 'locale', 'timezone',
            'is_active', 'created_at', 'updated_at', 'email_verified_at', 'email_set_at', 'username_set_at', 'last_login_at', 'last_login_ip',
            'two_factor_confirmed_at',
        ]);
        echo '{"profile":'.$this->encode($profile);
        echo ',"linked_identities":'.$this->encode($oidc['user_identities']['rows']);
        echo ',"roles":';
        $this->writeRows($this->roleNames($user)->select("{$this->rolesTable()}.name")->cursor(), static fn (stdClass $role): mixed => $role->name);
        echo ',"groups":';
        $this->writeRows($this->groupMemberships($user)->cursor(), static fn (stdClass $membership): stdClass => $membership);
        echo ',"sso_logouts":'.$this->encode($oidc['oidc_logout_revocations']['rows']);

        $conversations = DB::table(config('ai.conversations.tables.conversations', 'agent_conversations'))
            ->where('participant_id', $user->id)->where('participant_type', $user->getMorphClass());

        $sections = [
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

        echo ',"failed_sign_ins":'.$this->encode($failedSignIns).'}';
    }

    /**
     * Write one JSON array from a single streamed read. One statement keeps the list consistent
     * without a snapshot, and the cursor writes each entry instead of holding the whole list.
     *
     * @param  iterable<int, stdClass>  $rows
     * @param  Closure(stdClass): mixed  $entry
     */
    private function writeRows(iterable $rows, Closure $entry): void
    {
        echo '[';
        $separator = '';

        foreach ($rows as $row) {
            echo $separator.$this->encode($entry($row));
            $separator = ',';
        }

        echo ']';
    }

    private function rolesTable(): string
    {
        return config()->string('permission.table_names.roles');
    }

    /**
     * Roles assigned to the person. Read from the table: the relation shows one organisation at a time.
     */
    private function roleNames(User $user): Builder
    {
        $assignments = config()->string('permission.table_names.model_has_roles');
        $roles = $this->rolesTable();

        return DB::table($assignments)->join($roles, "{$roles}.id", '=', "{$assignments}.role_id")
            ->where("{$assignments}.model_type", $user->getMorphClass())->where("{$assignments}.model_id", $user->id)
            ->orderBy("{$roles}.name");
    }

    /**
     * Groups the person belongs to, whose roles they inherit, since when.
     */
    private function groupMemberships(User $user): Builder
    {
        return DB::table('user_group_user')->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
            ->where('user_group_user.user_id', $user->id)->orderBy('user_groups.name')
            ->select('user_groups.name', 'user_group_user.created_at');
    }

    /**
     * Failed sign-ins with the person's email and username since each became theirs: earlier ones can
     * belong to somebody else who used the same value. The IP address and browser are left out,
     * because the attempt can be another person's.
     *
     * @return list<array{created_at: string}>
     */
    private function failedSignIns(User $user): array
    {
        $identifiers = $this->ownedIdentifiers($user);

        if ($identifiers === []) {
            return [];
        }

        $attempts = [];

        foreach (DB::table('activity_log')->useWritePdo()->where('log_name', 'auth')->where('event', 'failed')->whereNull('causer_ref')
            ->where('created_at', '>', min(array_column($identifiers, 'since')))
            ->select('id', 'properties', 'created_at')->lazyById() as $entry) {
            $properties = json_decode((string) $entry->properties, true);
            $typed = $properties['identifier'] ?? null;
            // Entries from before 1.6 hold the typed value itself.
            $hash = $properties['identifier_hash'] ?? (is_string($typed) ? $this->signInIdentifiers->hash($typed) : null);
            $matches = array_filter($identifiers, static fn (array $identifier): bool => $entry->created_at > $identifier['since'] && in_array($hash, $identifier['hashes'], true));

            if ($matches !== []) {
                $attempts[] = ['created_at' => (string) $entry->created_at, 'matches' => $matches];
            }
        }

        // A value the account gave up during the read can already be somebody else's. An unchanged date
        // proves that it was this person's all along.
        $stillOwned = $this->ownedIdentifiers($user);
        $failures = [];

        foreach ($attempts as $attempt) {
            if (array_any($attempt['matches'], static fn (array $identifier, string $field): bool => ($stillOwned[$field] ?? null) === $identifier)) {
                $failures[] = ['created_at' => $attempt['created_at']];
            }
        }

        return $failures;
    }

    /**
     * Read from the primary, not from the account of the request, which can have changed since.
     *
     * @return array<string, array{hashes: list<string>, since: string}> by field, none while the dates are not kept
     */
    private function ownedIdentifiers(User $user): array
    {
        // A new instance looks again: the bound one remembers its first answer.
        $current = (new UserIdentifierDatesService)->isKept() ? User::query()->useWritePdo()->find($user->id) : null;
        $identifiers = [];

        foreach ($current === null ? [] : ['email', 'username'] as $field) {
            $value = $current->getAttribute($field);
            $since = $this->identifierSince($current, $field);

            if (is_string($value) && $since !== null) {
                $identifiers[$field] = ['hashes' => $this->signInIdentifiers->knownHashes($value), 'since' => $since];
            }
        }

        return $identifiers;
    }

    /**
     * The stored time after which attempts with the current email or username concern this person.
     * Times have whole seconds, so attempts in that second itself stay out: some can be earlier.
     *
     * @param  'email'|'username'  $field
     * @return string|null null when it is unknown since when the account has the value
     */
    private function identifierSince(User $user, string $field): ?string
    {
        $setAt = $user->getRawOriginal("{$field}_set_at");

        if (! is_string($setAt)) {
            return null;
        }

        $lastEntryAt = DB::table('activity_log')->useWritePdo()->whereIn('event', ['created', 'updated'])
            ->where('subject_type', $user->getMorphClass())->where('subject_id', $user->id)
            ->whereNotNull("attribute_changes->attributes->{$field}")
            ->max('created_at');

        return max($setAt, (string) $user->getRawOriginal('created_at'), (string) $lastEntryAt);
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
