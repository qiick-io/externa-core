<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Models\ApiKey;
use App\Services\Chat\ChatMentionService;
use App\Services\Users\UserErasureService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Anonymisation\ActivityAnonymiser;
use Qiick\Audit\Contracts\AuditAnonymiserContract;
use Qiick\Audit\Data\AnonymisationReportData;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Erasure\ErasureReport;
use Qiick\Audit\Models\Activity;
use stdClass;

/**
 * Anonymises the entries a person caused or is the subject of, then the entries of other people
 * that name the person in a known field, such as the members added to a group. AuditEraser records
 * both in the hash chain.
 *
 * An email or username can have belonged to somebody else before or after, so it counts only while
 * it was the person's. Failed sign-ins since 1.6 hold a keyed hash of the typed value and stay as they are.
 *
 * An API key of the person gets its new UUID in the entries about the key, so they still lead to the
 * revoked key. Its prefix, name and addresses get the tombstone, and so does the key reference of
 * the entries written through it.
 *
 * @phpstan-import-type ErasedApiKey from UserErasureService
 */
final readonly class ActivityAnonymiserService implements AuditAnonymiserContract
{
    /** Entries read at once: one can hold megabytes of item content. */
    public const int SCAN_PAGE_SIZE = 100;

    private const array USER_REFERENCE_FIELDS = [
        'user_id', 'user_ids', 'userId', 'userIds', 'owner_id', 'ownerId',
        'created_by_user_id', 'updated_by_user_id', 'requested_by_user_id',
    ];

    private const array USER_PUBLIC_ID_FIELDS = ['user_public_id', 'userPublicId'];

    private const array REUSABLE_VALUE_FIELDS = ['email', 'username'];

    /** The start of a chat message, which can mention the person. */
    private const string CHAT_PREVIEW_FIELD = 'body_preview';

    /** What the entries about an API key itself hold on its owner. */
    private const array API_KEY_FIELDS = ['name', 'key_prefix', 'ip_allowlist', 'last_used_ip'];

    private const array API_KEY_PUBLIC_ID_FIELDS = ['key_public_id', 'api_key_public_id'];

    /**
     * @param  list<array{value: string, since: string}>  $ownedValues
     * @param  list<ErasedApiKey>  $apiKeys
     */
    public function __construct(
        private ActivityAnonymiser $anonymiser,
        private array $ownedValues = [],
        private int $lastActivityId = 0,
        private array $apiKeys = [],
    ) {}

    /**
     * @param  list<array{value: string, since: string}>  $ownedValues  the person's email and username, with the UTC time each became theirs
     * @param  list<ErasedApiKey>  $apiKeys
     */
    public function forPerson(array $ownedValues, int $lastActivityId, array $apiKeys): self
    {
        return new self($this->anonymiser, $ownedValues, $lastActivityId, $apiKeys);
    }

    public function anonymise(ErasureSubjectData $subject): AnonymisationReportData
    {
        return $this->anonymiser->anonymise($subject);
    }

    public function anonymiseForErasure(
        Activity $activityModel,
        ErasureSubjectData $subject,
        array $publicIds,
        ?string $organisationId,
        string $mode,
        bool $isDryRun,
    ): ErasureReport {
        try {
            $report = $this->anonymiser->anonymiseForErasure($activityModel, $subject, $publicIds, $organisationId, $mode, $isDryRun);
            $mentions = $this->scrubMentions($activityModel, $subject, $publicIds, $organisationId, $isDryRun);
        } catch (QueryException $exception) {
            // AuditEraser replaces the exception, so this is the last place that knows the error code.
            Log::error('The activity log could not be anonymised.', ['sqlstate' => $exception->getCode(), 'driver_code' => $exception->errorInfo[1] ?? null]);

            throw $exception;
        }

        return new ErasureReport($report->package, $report->mode, $report->dryRun, [
            ...$report->stores,
            'mentions:'.$activityModel->getTable() => ['deleted' => 0, 'anonymised' => $mentions, 'kept' => 0, 'reason' => null],
        ]);
    }

    public function ownedRowsForExport(
        Activity $activityModel,
        ErasureSubjectData $subject,
        array $publicIds,
        ?string $organisationId,
    ): iterable {
        return $this->anonymiser->ownedRowsForExport($activityModel, $subject, $publicIds, $organisationId);
    }

    /**
     * Whether an entry still names the person, so an erasure has to come back for it.
     *
     * @param  list<string>  $publicIds
     */
    public function concerns(stdClass $row, ErasureSubjectData $subject, array $publicIds): bool
    {
        return ActivityAnonymiser::concernsPerson($row, $subject, $publicIds)
            || $this->mentionUpdates($row, $subject, $publicIds) !== [];
    }

    /** @param  list<string>  $publicIds */
    private function scrubMentions(Activity $activityModel, ErasureSubjectData $subject, array $publicIds, ?string $organisationId, bool $isDryRun): int
    {
        $rows = $activityModel->getConnection()->table($activityModel->getTable());
        $anonymised = 0;
        $candidates = (clone $rows)
            ->select(['id', 'properties', 'attribute_changes', 'created_at', 'subject_type', 'subject_id', 'subject_ref',
                'log_name', 'event', 'causer_type', 'causer_id', 'causer_ref'])
            ->where('is_erasure_record', false)
            ->where(static fn (Builder $free) => $free->whereNull('retain_until')->orWhere('retain_until', '<=', $activityModel->fromDateTime(Carbon::now('UTC'))))
            ->when($organisationId !== null, static fn (Builder $scoped) => $scoped->where('organisation_id', $organisationId));

        foreach ($candidates->lazyById(self::SCAN_PAGE_SIZE) as $candidate) {
            if ($this->mentionUpdates($candidate, $subject, $publicIds) === []) {
                continue;
            }

            if (! $isDryRun) {
                // Read again under a lock: another erasure or a new hold may have changed the entry.
                $row = (clone $candidates)->where('id', $candidate->id)->lockForUpdate()->first();
                $updates = $row === null ? [] : $this->mentionUpdates($row, $subject, $publicIds);

                if ($updates === []) {
                    continue;
                }

                (clone $rows)->where('id', $candidate->id)
                    ->update([...$updates, 'anonymised_at' => $activityModel->fromDateTime(Carbon::now('UTC'))]);
            }

            $anonymised++;
        }

        return $anonymised;
    }

    /**
     * @param  list<string>  $publicIds
     * @return array<string, string> the changed JSON columns
     */
    private function mentionUpdates(stdClass $row, ErasureSubjectData $subject, array $publicIds): array
    {
        $updates = [];
        // Times have whole seconds, so an entry of the second itself can be of the previous owner.
        $ownedValues = $row->id > $this->lastActivityId ? [] : array_column(
            array_filter($this->ownedValues, static fn (array $owned): bool => $row->created_at > $owned['since']),
            'value',
        );
        $ownedValues = array_map(self::normalise(...), $ownedValues);
        $isAnonymousSignInFailure = $row->log_name === 'auth' && $row->event === 'failed'
            && $row->causer_type === null && $row->causer_id === null && $row->causer_ref === null;

        $isAboutApiKey = $row->subject_type === (new ApiKey)->getMorphClass()
            && in_array((string) ($row->subject_ref ?? $row->subject_id), array_map(strval(...), array_column($this->apiKeys, 'id')), true);

        foreach (['properties', 'attribute_changes'] as $column) {
            $values = json_decode((string) $row->{$column}, true);

            if (! is_array($values)) {
                continue;
            }

            $scrubbed = $this->scrub($values, $subject->refs[0]->id, $publicIds, $ownedValues);
            // Only the top-level login field of legacy anonymous failures holds the typed identifier.
            if ($isAnonymousSignInFailure && $column === 'properties' && is_string($values['identifier'] ?? null)
                && in_array(self::normalise($values['identifier']), $ownedValues, true)) {
                $scrubbed['identifier'] = null;
            }

            $scrubbed = $this->scrubApiKeys($scrubbed, $subject->tombstone, $isAboutApiKey);

            if ($scrubbed !== $values) {
                $updates[$column] = json_encode($scrubbed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }

        return $updates;
    }

    /**
     * Only known structured fields and mentions identify accounts. Keep unrelated free text and network data.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $publicIds
     * @param  list<string>  $ownedValues
     * @return array<array-key, mixed>
     */
    private function scrub(array $values, string $userId, array $publicIds, array $ownedValues): array
    {
        $isUser = static fn (mixed $value): bool => (is_int($value) || is_string($value)) && (string) $value === $userId;

        foreach ($values as $key => $value) {
            if (in_array($key, self::USER_REFERENCE_FIELDS, true)) {
                if (is_array($value)) {
                    $values[$key] = array_values(array_filter($value, static fn (mixed $id): bool => ! $isUser($id)));
                } elseif ($isUser($value)) {
                    $values[$key] = null;
                }
            } elseif (in_array($key, self::USER_PUBLIC_ID_FIELDS, true)) {
                if (is_string($value) && in_array(strtolower($value), $publicIds, true)) {
                    $values[$key] = null;
                }
            } elseif (in_array($key, self::REUSABLE_VALUE_FIELDS, true) && is_string($value)) {
                if (in_array(self::normalise($value), $ownedValues, true)) {
                    $values[$key] = null;
                }
            } elseif ($key === self::CHAT_PREVIEW_FIELD && is_string($value)) {
                $values[$key] = ChatMentionService::withoutMentionsOf((int) $userId, $value);
            } elseif (is_array($value)) {
                $values[$key] = $this->scrub($value, $userId, $publicIds, $ownedValues);
            }
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function scrubApiKeys(array $values, string $tombstone, bool $isAboutApiKey): array
    {
        $replacements = array_change_key_case(array_column($this->apiKeys, 'newUuid', 'uuid'));

        foreach ($values as $key => $value) {
            if ($isAboutApiKey && $value !== null && in_array($key, self::API_KEY_FIELDS, true)) {
                $values[$key] = $tombstone;
            } elseif ((in_array($key, self::API_KEY_PUBLIC_ID_FIELDS, true) || ($isAboutApiKey && $key === 'uuid')) && is_string($value)) {
                $values[$key] = $replacements[strtolower($value)] ?? $value;
            } elseif (is_array($value)) {
                $values[$key] = $this->scrubApiKeys($value, $tombstone, $isAboutApiKey);
            }
        }

        return $values;
    }

    private static function normalise(string $identifier): string
    {
        return mb_strtolower(trim($identifier));
    }
}
