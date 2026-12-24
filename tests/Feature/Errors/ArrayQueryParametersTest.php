<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->withoutVite();
    $this->user = User::factory()->create();
    $this->user->assignRole(RoleEnum::SuperAdmin->value);
});

it('ignores a text parameter sent as an array', function (string $url): void {
    $this->actingAs($this->user)->get($url)->assertOk();
})->with([
    '/users?sort[]=id',
    '/groups?direction[]=asc',
    '/settings/roles?sort[]=id',
    '/activity-logs?log_name[]=x',
    '/activity-logs?date[]=x&event[]=x&subject_type[]=x',
    '/demo/cities?q[]=a',
    '/chat/options/collections?q[]=a',
]);

it('exports csv when the export format is an array', function (): void {
    $collection = Collection::factory()->create();

    $this->actingAs($this->user)
        ->get("/collections/{$collection->id}/items/export?format[]=json")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
});

it('asks for the preview token when it is sent as an array', function (): void {
    $this->getJson('/api/v1/preview?token[]=x')->assertUnprocessable();
});
