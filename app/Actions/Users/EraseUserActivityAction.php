<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\Activity;
use App\Services\Activity\ActivityAnonymiserService;
use App\Services\Auth\SignInIdentifierService;
use Qiick\Audit\Data\ErasureSubjectData;
use Qiick\Audit\Data\MorphReferenceData;
use Qiick\Audit\Erasure\AuditEraser;

/** Removes a person from the activity log and keeps the events. Entries under legal hold stay as they are. */
final class EraseUserActivityAction
{
    public function __construct(
        private readonly AuditEraser $eraser,
        private readonly ActivityAnonymiserService $anonymiser,
        private readonly SignInIdentifierService $signInIdentifiers,
    ) {}

    /**
     * @param  array{userId: int, userPublicId: string, morphClass: string, publicIds: list<string>, identifiers: list<string>, loginIdentifiers?: list<string>}  $subject
     * @return int|null the entries changed, or null while a legal hold keeps some of them
     */
    public function execute(array $subject): ?int
    {
        $identifiers = [...$subject['identifiers'], ...array_merge(...array_map($this->signInIdentifiers->knownHashes(...), $subject['loginIdentifiers'] ?? [$subject['identifiers'][0]]))];
        $changed = 0;

        // Every entry belongs to an organisation, whose chain also needs the proof of the erasure.
        foreach (Activity::query()->toBase()->distinct()->pluck('organisation_id') as $organisationId) {
            $changed += $this->eraser->erase(
                (string) $subject['userId'],
                $subject['userPublicId'],
                AuditEraser::DELETE,
                $subject['publicIds'],
                $identifiers,
                $organisationId,
            )->changed();
        }

        return $this->hasHeldEntries($subject, $identifiers) ? null : $changed;
    }

    /**
     * @param  array{userId: int, userPublicId: string, morphClass: string, publicIds: list<string>, identifiers: list<string>, loginIdentifiers?: list<string>}  $subject
     * @param  list<string>  $identifiers
     */
    private function hasHeldEntries(array $subject, array $identifiers): bool
    {
        $publicIds = array_map(strtolower(...), [$subject['userPublicId'], ...$subject['publicIds']]);
        $person = new ErasureSubjectData(
            [new MorphReferenceData($subject['morphClass'], (string) $subject['userId'])],
            config()->string('audit.erasure_tombstone'),
            [...$identifiers, ...$publicIds],
        );

        return Activity::query()->toBase()->where('retain_until', '>', now('UTC'))->where('is_erasure_record', false)
            ->lazyById()
            ->contains(fn (\stdClass $entry): bool => $this->anonymiser->concerns($entry, $person, $publicIds));
    }
}
