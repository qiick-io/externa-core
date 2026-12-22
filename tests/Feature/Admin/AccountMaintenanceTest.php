<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->administrator = User::factory()->create();
    $this->administrator->assignRole(RoleEnum::SuperAdmin->value);
});

it('preserves a thread and other participants messages when removing its original author', function (): void {
    $author = User::factory()->create();
    $thread = Chat::factory()->create(['created_by_user_id' => $author->id]);
    $message = CollectionItemChatMessage::query()->create([
        'chat_id' => $thread->id,
        'user_id' => $this->administrator->id,
        'body' => 'A retained contribution',
    ]);
    $author->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $author))->assertRedirect();
    $this->assertModelMissing($author);
    $this->assertModelExists($message);
    $this->assertDatabaseHas('chats', ['id' => $thread->id, 'created_by_user_id' => null]);
});

it('erases identifying attributes from the activity history of a deleted account', function (): void {
    $member = User::factory()->create();
    activity()->performedOn($member)->withProperties(['email' => $member->email])->log('Profile updated');
    $member->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();
    $this->assertModelMissing($member);
    expect(Activity::query()->pluck('properties')->toJson())->not->toContain($member->email);
    $this->assertDatabaseHas('erasure_requests', ['status' => 'completed', 'subject' => null]);
});

it('keeps at least one active instance administrator', function (): void {
    $this->actingAs($this->administrator)
        ->putJson(route('users.update', $this->administrator), ['is_active' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_active');

    expect($this->administrator->refresh()->is_active)->toBeTrue();
});

it('allows a recently confirmed member to download their own profile and message history', function (): void {
    $member = User::factory()->create();
    $thread = Chat::factory()->create(['created_by_user_id' => $member->id]);
    $thread->messages()->create(['user_id' => $member->id, 'body' => 'My note']);
    $thread->messages()->create(['user_id' => $this->administrator->id, 'body' => 'Someone else’s note']);

    $response = $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->get('/settings/profile/export')->assertOk()->assertDownload('personal-data.json');

    $export = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($export['profile']['email'])->toBe($member->email)
        ->and($export['profile'])->not->toHaveKey('password')
        ->and(array_column($export['chat_messages'], 'body'))->toBe(['My note']);
});
