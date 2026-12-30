<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Queue;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * Work for an unbounded set of users, kept out of the request.
 *
 * The dispatched job only finds the users and queues one copy of itself per batch, so no single
 * job grows with the audience. A batch can run twice (retry, lost worker): `deliver()` must be
 * safe to repeat.
 */
abstract class FanOutToUsersJob implements ShouldQueue
{
    use Queueable;

    public const int BATCH_SIZE = 100;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int>|null Null until the audience is split into batches. */
    public ?array $userIds = null;

    /** Queue workers start without an organisation, and roles only resolve inside one. */
    public readonly ?string $organisationId;

    public function __construct()
    {
        $organisationId = app(TeamContextContract::class)->currentId();
        $this->organisationId = $organisationId === null ? null : (string) $organisationId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(OrganisationScopeService $organisations): void
    {
        $work = fn () => $this->userIds === null ? $this->queueBatches() : $this->deliver($this->userIds);

        $this->organisationId === null ? $work() : $organisations->runInOrganisation($this->organisationId, $work);
    }

    /**
     * @return list<int>
     */
    abstract protected function recipientIds(): array;

    /**
     * @param  list<int>  $userIds
     */
    abstract protected function deliver(array $userIds): void;

    private function queueBatches(): void
    {
        $batches = array_map(function (array $userIds): static {
            $batch = clone $this;
            $batch->userIds = $userIds;
            // The running queue job cannot be serialized into the next one.
            $batch->job = null;

            return $batch;
        }, array_chunk($this->recipientIds(), self::BATCH_SIZE));

        if ($batches !== []) {
            Queue::bulk($batches);
        }
    }
}
