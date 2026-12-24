<?php

declare(strict_types=1);

use App\Actions\Chat\PinChatMessageAction;
use App\Actions\Chat\ToggleChatReactionAction;
use App\Enums\PermissionEnum;
use App\Events\ItemChatMessageCreatedEvent;
use App\Events\ItemChatMessageUpdatedEvent;
use App\Events\ItemChatReactionToggledEvent;
use App\Models\Collection;
use App\Models\CollectionItemChatMessage;
use App\Models\CollectionItemChatReaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Event;

/*
 * Chat lets people find each other by name. Email addresses belong to the user list, so chat
 * shows and searches them only for a viewer who may open that list.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->viewer = User::factory()->create();
    $this->viewer->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanShowChat->value, PermissionEnum::CanCreateDirectChats->value);
    User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Stranger', 'email' => 'private@example.test'])
        ->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanShowChat->value);
    User::factory()->create(['first_name' => '', 'last_name' => '', 'email' => 'nameless@example.test'])
        ->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanShowChat->value);
    $collection = Collection::factory()->create();
    $this->urls = [
        route('collections.items.chat.mentions', [$collection, $collection->items()->create([])]),
        route('chat.options.users'),
        route('chat.options.directory'),
    ];
});

it('hides email addresses from a viewer who may not list users', function (): void {
    foreach ($this->urls as $url) {
        $all = $this->actingAs($this->viewer)->getJson($url)->assertOk()->getContent();
        $byName = $this->getJson($url.'?q=Ada')->assertOk()->getContent();
        $byEmail = $this->getJson($url.'?q=private')->assertOk()->getContent();

        expect($all)->toContain('Ada Stranger')->not->toContain('example.test')
            ->and($byName)->toContain('Ada Stranger')
            ->and($byEmail)->not->toContain('Ada Stranger');
    }
});

it('keeps them for a viewer who may list users', function (): void {
    $this->viewer->givePermissionTo(PermissionEnum::CanShowUsers->value);

    foreach ($this->urls as $url) {
        expect($this->actingAs($this->viewer)->getJson($url.'?q=private')->assertOk()->getContent())
            ->toContain('Ada Stranger')->toContain('private@example.test');
    }
});

it('names a person without a name by number in threads, the hub and broadcasts', function (bool $canListUsers): void {
    Event::fake([ItemChatMessageCreatedEvent::class, ItemChatMessageUpdatedEvent::class, ItemChatReactionToggledEvent::class]);
    if ($canListUsers) {
        $this->viewer->givePermissionTo(PermissionEnum::CanShowUsers->value);
    }
    $nameless = User::query()->where('email', 'nameless@example.test')->sole();
    $nameless->givePermissionTo(PermissionEnum::CanCreateDirectChats->value);
    $label = $canListUsers ? 'nameless@example.test' : '#'.$nameless->id;
    $chat = $this->actingAs($nameless)->postJson(route('chat.threads.store'), ['kind' => 'direct', 'user_ids' => [$this->viewer->id, User::query()->where('first_name', 'Ada')->sole()->id]])->assertSuccessful()->json('chat.id');
    $first = $this->postJson(route('chat.messages.store', $chat), ['body' => 'Hello', 'mentioned_user_ids' => []])->assertCreated()->json('message.id');
    $this->actingAs($this->viewer);
    $this->postJson(route('chat.messages.store', $chat), ['body' => '@[user:'.$nameless->id.'] Hi', 'mentioned_user_ids' => [$nameless->id], 'reply_to_id' => $first])->assertCreated();
    $message = CollectionItemChatMessage::query()->findOrFail($first);
    app(ToggleChatReactionAction::class)->execute($message->chat, $message, $nameless, CollectionItemChatReaction::ALLOWED[0]);
    app(PinChatMessageAction::class)->execute($message->chat, $message, $this->viewer, true);

    foreach ([route('chat.messages.index', $chat), route('chat.threads.index').'?tab=private', route('chat.threads.index').'?tab=private&q=hello'] as $url) {
        $content = $this->getJson($url)->assertOk()->getContent();
        expect($content)->toContain($label);
        $canListUsers || expect($content)->not->toContain('nameless@example.test');
    }
    expect(str_contains((string) $this->getJson(route('chat.threads.index').'?tab=private&q=nameless')->assertOk()->getContent(), (string) $chat))->toBe($canListUsers);

    // A broadcast reaches everybody in the thread, so it never names a person by email.
    foreach ([ItemChatMessageCreatedEvent::class, ItemChatMessageUpdatedEvent::class, ItemChatReactionToggledEvent::class] as $event) {
        Event::assertDispatched($event);
        Event::assertNotDispatched($event, fn (object $sent): bool => str_contains((string) json_encode(get_object_vars($sent)), 'nameless@example.test'));
    }
})->with(['viewer without the user list' => false, 'viewer with the user list' => true]);
