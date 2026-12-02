<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Enums\PermissionEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    config()->set('ai.max_concurrent_streams_per_user', 2);
});

test('a user streaming the maximum number of AI responses gets 429 for one more', function () {
    $heldSlots = [
        Cache::lock("ai-stream:{$this->user->id}:0", 600),
        Cache::lock("ai-stream:{$this->user->id}:1", 600),
    ];

    foreach ($heldSlots as $heldSlot) {
        expect($heldSlot->get())->toBeTrue();
    }

    AppAssistant::fake(['Should not run']);

    $this->actingAs($this->user)
        ->postJson(route('ai.chat'), ['message' => 'One more'])
        ->assertTooManyRequests();

    AppAssistant::assertNeverPrompted();

    $otherUser = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);

    $this->actingAs($otherUser)
        ->postJson(route('ai.chat'), ['message' => 'Someone else'])
        ->assertOk();
});

test('the stream slot is released once the response is done', function () {
    AppAssistant::fake(['First', 'Second', 'Third']);

    foreach (['First', 'Second', 'Third'] as $prompt) {
        $this->actingAs($this->user)
            ->postJson(route('ai.chat'), ['message' => $prompt])
            ->assertOk();
    }

    expect(Cache::lock("ai-stream:{$this->user->id}:0", 600)->get())->toBeTrue();
});
