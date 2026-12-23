<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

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
