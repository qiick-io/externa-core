<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Events\ChatUnreadUpdatedEvent;
use App\Jobs\Chat\BroadcastChatUnreadJob;
use App\Jobs\Chat\NotifyChatRecipientsJob;
use App\Jobs\Collections\NotifyItemReviewersJob;
use App\Jobs\FanOutToUsersJob;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemChatMessage;
use App\Models\Organisation;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ItemApprovalNotification;
use App\Services\Chat\ChatUnreadService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Settings\SettingsScopeRefService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * Notifying a large audience happens on a real queue worker, in batches, and a retried batch
 * never notifies anyone twice.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    config(['queue.default' => 'database']);
});

/** @return array{author: User, collection: Collection, item: CollectionItem} */
function fanOutKitchen(array $collectionAttributes = []): array
{
    $author = grantCollectionPermissions(User::factory()->create(), [...allCollectionPermissions(), PermissionEnum::CanShowChat->value]);
    $collection = Collection::factory()->create($collectionAttributes);

    return ['author' => $author, 'collection' => $collection, 'item' => $collection->items()->create([])];
}

/**
 * Users who share the author's role, written in bulk.
 *
 * @return list<int>
 */
function fanOutAudience(User $author, int $count): array
{
    $firstId = (int) User::query()->max('id');
    $rows = User::factory()->count($count)->make()->map(fn (User $user): array => [
        ...$user->getAttributes(),
        'public_id' => (string) Str::uuid7(),
        'organisation_id' => Organisation::DEFAULT_ID,
    ]);
    $rows->chunk(200)->each(fn ($chunk) => DB::table('users')->insert($chunk->all()));
    $ids = User::query()->where('id', '>', $firstId)->pluck('id')->all();

    $role = (array) DB::table('model_has_roles')->where('model_id', $author->id)->first();
    foreach (array_chunk($ids, 200) as $chunk) {
        DB::table('model_has_roles')->insert(array_map(fn (int $id): array => [...$role, 'model_id' => $id], $chunk));
    }

    return $ids;
}

/** @param list<int> $userIds */
function subscribeToCollection(array $userIds, Collection $collection): void
{
    foreach (array_chunk($userIds, 200) as $chunk) {
        Setting::query()->insert(array_map(fn (int $id): array => [
            'scope' => SettingsRepositoryService::SCOPE_USER,
            'scope_id' => $id,
            'scope_ref' => SettingsScopeRefService::scopeRefFromScopeId($id),
            'group' => ChatUnreadService::NOTIFY_GROUP,
            'key' => ChatUnreadService::NOTIFY_KEY,
            'value' => json_encode([$collection->id]),
        ], $chunk));
    }
}

function workFanOutQueue(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0]);
    // The worker leaves no organisation behind; requests in this test need the default one.
    app(TeamContextContract::class)->switchTo(Organisation::DEFAULT_ID);
}

function requestQueryCount(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('a message to a large audience is answered before anyone is notified, then reaches everyone once', function (): void {
    ['author' => $author, 'collection' => $collection, 'item' => $item] = fanOutKitchen();
    $send = function () use ($author, $collection, $item): void {
        // Touching the chat twice within a second saves nothing: keep the query count comparable.
        $this->travel(1)->minutes();
        $this->actingAs($author)
            ->postJson(route('collections.items.chat.store', [$collection, $item]), ['body' => 'hello'])
            ->assertCreated();
    };

    $send();
    $queriesWithoutSubscribers = requestQueryCount($send);
    DB::table('jobs')->delete();

    $subscriberIds = fanOutAudience($author, 1000);
    subscribeToCollection($subscriberIds, $collection);

    expect(requestQueryCount($send))->toBe($queriesWithoutSubscribers)
        ->and(DatabaseNotification::query()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(2);

    workFanOutQueue();

    expect(DatabaseNotification::query()->pluck('notifiable_id')->sort()->values()->all())->toBe($subscriberIds)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a batch that fails halfway notifies the rest on retry and nobody twice', function (): void {
    ['author' => $author, 'collection' => $collection, 'item' => $item] = fanOutKitchen();
    $subscriberIds = fanOutAudience($author, 5);
    subscribeToCollection($subscriberIds, $collection);
    $hasFailed = false;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use ($subscriberIds, &$hasFailed): void {
        if (! $hasFailed && $event->notifiable->id === $subscriberIds[2]) {
            $hasFailed = true;

            throw new RuntimeException('Delivery failed');
        }
    });

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $item]), ['body' => 'hello'])
        ->assertCreated();
    workFanOutQueue();

    expect(DatabaseNotification::query()->count())->toBe(4);

    $this->travel(1)->minutes();
    workFanOutQueue();
    // A worker lost after its last send leaves the whole fan-out to run again.
    NotifyChatRecipientsJob::dispatch(CollectionItemChatMessage::query()->sole()->id);
    workFanOutQueue();

    expect($hasFailed)->toBeTrue()
        ->and(DatabaseNotification::query()->pluck('notifiable_id')->sort()->values()->all())->toBe($subscriberIds)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('subscribers get their unread totals from the queue and hear the sound once', function (): void {
    ['author' => $author, 'collection' => $collection, 'item' => $item] = fanOutKitchen();
    $subscriberIds = fanOutAudience($author, 1);
    subscribeToCollection($subscriberIds, $collection);
    Event::fake([ChatUnreadUpdatedEvent::class]);
    $toSubscriber = fn (ChatUnreadUpdatedEvent $event): bool => $event->userId === $subscriberIds[0];

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $item]), ['body' => 'hello'])
        ->assertCreated();
    Event::assertNotDispatched(ChatUnreadUpdatedEvent::class, $toSubscriber);

    workFanOutQueue();
    BroadcastChatUnreadJob::dispatch(CollectionItemChatMessage::query()->sole()->id, []);
    workFanOutQueue();

    $events = Event::dispatched(ChatUnreadUpdatedEvent::class, $toSubscriber)->flatten();
    expect($events->pluck('collection')->all())->toBe([1, 1])
        ->and($events->pluck('playSound')->all())->toBe([true, false]);
});

test('a message deleted before the worker runs notifies nobody', function (): void {
    ['author' => $author, 'collection' => $collection, 'item' => $item] = fanOutKitchen();
    subscribeToCollection(fanOutAudience($author, 1), $collection);

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $item]), ['body' => 'hello'])
        ->assertCreated();
    CollectionItemChatMessage::query()->sole()->delete();
    workFanOutQueue();

    expect(DatabaseNotification::query()->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('reviewers are notified in batches by the queue, in the submitter language and once per submission', function (): void {
    ['author' => $author, 'collection' => $collection, 'item' => $item] = fanOutKitchen(['versioning' => true, 'approvals_required' => true]);
    $item->forceFill(['draft_data' => ['title' => 'staging']])->save();
    $author->forceFill(['locale' => 'de'])->save();
    $reviewerIds = fanOutAudience($author, FanOutToUsersJob::BATCH_SIZE + 1);

    $this->actingAs($author)
        ->post(route('collections.items.submit-for-review', [$collection, $item]))
        ->assertSessionHas('success');
    expect(DatabaseNotification::query()->count())->toBe(0);
    app()->setLocale('en');

    $payload = DB::table('jobs')->value('payload');
    workFanOutQueue();
    // The same job, delivered again.
    Queue::connection('database')->pushRaw($payload);
    workFanOutQueue();

    expect(DatabaseNotification::query()->pluck('notifiable_id')->sort()->values()->all())->toBe($reviewerIds)
        ->and(DatabaseNotification::query()->first()->data['title'])->toBe('Bereit zur Prüfung');

    $reviewer = User::query()->findOrFail($reviewerIds[0]);
    $this->actingAs($reviewer)
        ->post(route('collections.items.reject', [$collection, $item]), ['rejection_note' => 'No'])
        ->assertSessionHas('success');
    expect($author->notifications()->count())->toBe(0);
    workFanOutQueue();
    expect($author->notifications()->sole()->data['action'])->toBe('rejected');

    $this->actingAs($author)
        ->post(route('collections.items.submit-for-review', [$collection, $item]))
        ->assertSessionHas('success');
    workFanOutQueue();

    expect($reviewer->notifications()->count())->toBe(2);
});

test('the fan-out resolves roles in the organisation it was dispatched from', function (): void {
    $organisation = Organisation::query()->forceCreate(['name' => 'Second']);
    app(TeamContextContract::class)->switchTo($organisation->id);
    $actor = grantCollectionPermissions(User::factory()->create(['organisation_id' => $organisation->id]));
    $reviewer = grantCollectionPermissions(User::factory()->create(['organisation_id' => $organisation->id]));

    NotifyItemReviewersJob::dispatch(new ItemApprovalNotification('submitted', 1, 'Posts', 1, 'Ada'), $actor->id);
    workFanOutQueue();

    expect($reviewer->notifications()->count())->toBe(1)
        ->and(DatabaseNotification::query()->count())->toBe(1);
});
