<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\Activity;
use App\Services\Activity\ActivityAnonymiserService;
use App\Services\Users\UserErasureService;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Erasure\AuditEraser;

/**
 * Removes a person from the activity log and keeps the events. Entries under legal hold stay as they are.
 *
 * @phpstan-import-type ErasureSubject from UserErasureService
 */
final class EraseUserActivityAction
{
    public function __construct(private readonly ActivityAnonymiserService $anonymiser) {}

    /**
     * @param  ErasureSubject  $subject
     * @return int|null the entries changed, or null while a legal hold keeps some of them
     */
    public function execute(array $subject): ?int
    {
        $anonymiser = $this->anonymiser->withOwnedValues($subject['ownedValues'] ?? [], $subject['lastActivityId'] ?? 0);
        $eraser = new AuditEraser($anonymiser);
        // Looked up before and after, so a hold that ends or starts in between is not forgotten.
        $hadHeldEntries = $this->hasHeldEntries($anonymiser, $subject);
        $changed = 0;

        // Every entry belongs to an organisation, whose chain also needs the proof of the erasure.
        foreach (Activity::query()->toBase()->distinct()->pluck('organisation_id') as $organisationId) {
            $changed += $eraser->erase(
                (string) $subject['userId'],
                $subject['userPublicId'],
                AuditEraser::DELETE,
                $subject['publicIds'],
                $subject['identifiers'],
                $organisationId,
            )->changed();
        }

        return $hadHeldEntries || $this->hasHeldEntries($anonymiser, $subject) ? null : $changed;
    }

    /** @param  ErasureSubject  $subject */
    private function hasHeldEntries(ActivityAnonymiserService $anonymiser, array $subject): bool
    {
        $publicIds = array_map(strtolower(...), [$subject['userPublicId'], ...$subject['publicIds']]);
        $person = new ErasureSubjectData(
            [new MorphReferenceData($subject['morphClass'], (string) $subject['userId'])],
            config()->string('audit.erasure_tombstone'),
            [...$subject['identifiers'], ...$publicIds],
        );

        return Activity::query()->toBase()->where('retain_until', '>', now('UTC'))->where('is_erasure_record', false)
            ->lazyById()
            ->contains(fn (\stdClass $entry): bool => $anonymiser->concerns($entry, $person, $publicIds));
    }
}
