<?php

declare(strict_types=1);

namespace App\Jobs\Collections;

use App\Enums\PermissionEnum;
use App\Jobs\FanOutToUsersJob;
use App\Models\User;
use App\Notifications\ItemApprovalNotification;
use App\Services\Notifications\NotificationOnceSenderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Tell everyone who can approve that an item is waiting for review.
 */
class NotifyItemReviewersJob extends FanOutToUsersJob
{
    /** One submission: an item that is rejected and submitted again is announced again. */
    public readonly string $submissionId;

    public function __construct(
        public readonly ItemApprovalNotification $notification,
        public readonly int $actorId,
    ) {
        parent::__construct();
        $this->submissionId = (string) Str::uuid();
    }

    protected function recipientIds(): array
    {
        return array_values($this->reviewers()->pluck('id')->map(intval(...))->all());
    }

    protected function deliver(array $userIds): void
    {
        app(NotificationOnceSenderService::class)->send(
            $this->reviewers()->whereIn('id', $userIds)->get(),
            'item-approval/'.$this->submissionId,
            fn (): ItemApprovalNotification => clone $this->notification,
        );
    }

    /**
     * @return Builder<User>
     */
    private function reviewers(): Builder
    {
        return User::permission(PermissionEnum::CanApproveCollections->value)->where('id', '!=', $this->actorId);
    }
}
