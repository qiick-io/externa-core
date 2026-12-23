<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification as NotificationSender;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Sends a stored notification at most once per user, however often the caller is retried.
 *
 * The notification id is derived from the key and the user, so the primary key of the
 * notifications table settles a race between two workers.
 */
class NotificationOnceSenderService
{
    /**
     * @param  Collection<int, User>  $users
     * @param  string  $deduplicationKey  Identifies the occurrence being announced
     * @param  Closure(User): Notification  $notificationFor  Must deliver through the database channel first
     *
     * @throws Throwable The first delivery failure, after every other user was tried
     */
    public function send(Collection $users, string $deduplicationKey, Closure $notificationFor): void
    {
        $idFor = fn (User $user): string => Uuid::uuid5(Uuid::NAMESPACE_URL, $deduplicationKey.'/'.$user->id)->toString();
        $delivered = DatabaseNotification::query()
            ->whereIn('id', $users->map($idFor)->values())
            ->pluck('id')
            ->flip();
        $failure = null;

        foreach ($users as $user) {
            $id = $idFor($user);

            if ($delivered->has($id)) {
                continue;
            }

            $notification = $notificationFor($user);
            $notification->id = $id;

            try {
                NotificationSender::sendNow($user, $notification);
            } catch (UniqueConstraintViolationException) {
                // Another worker delivered it since the lookup.
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
