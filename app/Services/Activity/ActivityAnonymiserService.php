<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Services\Auth\SignInIdentifierService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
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
 */
final class ActivityAnonymiserService implements AuditAnonymiserContract
{
    private const array USER_REFERENCE_FIELDS = [
        'user_id', 'user_ids', 'userId', 'userIds', 'owner_id', 'ownerId',
        'created_by_user_id', 'updated_by_user_id', 'requested_by_user_id',
    ];

    private const array USER_ATTRIBUTE_FIELDS = [
        'email', 'identifier_hash', 'username', 'user_public_id', 'userPublicId',
    ];

    public function __construct(
        private readonly ActivityAnonymiser $anonymiser,
        private readonly SignInIdentifierService $signInIdentifiers,
    ) {}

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
        $report = $this->anonymiser->anonymiseForErasure($activityModel, $subject, $publicIds, $organisationId, $mode, $isDryRun);
        $mentions = $this->scrubMentions($activityModel, $subject, $organisationId, $isDryRun);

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
    ): array {
        return $this->anonymiser->ownedRowsForExport($activityModel, $subject, $publicIds, $organisationId);
    }

    /**
     * Whether an entry still names the person, so an erasure has to come back for it.
     *
     * @param  list<string>  $publicIds
     */
    public function concerns(stdClass $row, ErasureSubjectData $subject, array $publicIds): bool
    {
        return ActivityAnonymiser::rowOwnership($row, $subject, $publicIds, 'subject_ref', 'causer_ref') !== null
            || $this->mentionUpdates($row, $subject) !== [];
    }

    private function scrubMentions(Activity $activityModel, ErasureSubjectData $subject, ?string $organisationId, bool $isDryRun): int
    {
        $rows = $activityModel->getConnection()->table($activityModel->getTable());
        $anonymised = 0;
        $candidates = (clone $rows)
            ->select(['id', 'properties', 'attribute_changes'])
            ->where('is_erasure_record', false)
            ->where(static fn (Builder $free) => $free->whereNull('retain_until')->orWhere('retain_until', '<=', $activityModel->fromDateTime(Carbon::now('UTC'))))
            ->when($organisationId !== null, static fn (Builder $scoped) => $scoped->where('organisation_id', $organisationId));

        foreach ($candidates->lazyById() as $candidate) {
            if ($this->mentionUpdates($candidate, $subject) === []) {
                continue;
            }

            if (! $isDryRun) {
                // Read again under a lock: another erasure or a new hold may have changed the entry.
                $row = (clone $candidates)->where('id', $candidate->id)->lockForUpdate()->first();
                $updates = $row === null ? [] : $this->mentionUpdates($row, $subject);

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

    /** @return array<string, string> the changed JSON columns */
    private function mentionUpdates(stdClass $row, ErasureSubjectData $subject): array
    {
        $updates = [];

        foreach (['properties', 'attribute_changes'] as $column) {
            $values = json_decode((string) $row->{$column}, true);

            if (! is_array($values)) {
                continue;
            }

            $scrubbed = $this->scrub($values, $subject);

            if ($scrubbed !== $values) {
                $updates[$column] = json_encode($scrubbed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }

        return $updates;
    }

    /**
     * Only known structured fields identify accounts. Keep unrelated free text and network data.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function scrub(array $values, ErasureSubjectData $subject): array
    {
        $userId = $subject->refs[0]->id;
        $isUser = static fn (mixed $value): bool => (is_int($value) || is_string($value)) && (string) $value === $userId;
        $identifiers = array_map(self::normalise(...), $subject->identifiers);

        foreach ($values as $key => $value) {
            if (in_array($key, self::USER_REFERENCE_FIELDS, true)) {
                if (is_array($value)) {
                    $values[$key] = array_values(array_filter($value, static fn (mixed $id): bool => ! $isUser($id)));
                } elseif ($isUser($value)) {
                    $values[$key] = null;
                }
            } elseif ($key === 'identifier') {
                // Failed sign-ins before 1.6 stored what was typed. Only the login identifiers are hashed for an
                // erasure, so another account whose email is this person's display name does not match.
                if (is_string($value) && in_array($this->signInIdentifiers->hash($value), $identifiers, true)) {
                    $values[$key] = null;
                }
            } elseif (in_array($key, self::USER_ATTRIBUTE_FIELDS, true) && is_string($value) && in_array(self::normalise($value), $identifiers, true)) {
                $values[$key] = null;
            } elseif (is_array($value)) {
                $values[$key] = $this->scrub($value, $subject);
            }
        }

        return $values;
    }

    private static function normalise(string $identifier): string
    {
        return mb_strtolower(trim($identifier));
    }
}
