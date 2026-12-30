<?php

use App\Models\User;
use App\Services\Api\MiniUserMapperService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

test('mini user mapper returns null for missing user', function () {
    expect(app(MiniUserMapperService::class)->toArray(null, new Request))->toBeNull();
});

test('mini user mapper maps id public_id name and hides the email from a caller who cannot list users', function () {
    $user = new User([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
    ]);
    $user->id = 42;
    $user->public_id = '018f3a6c-0000-7000-8000-000000000042';
    $user->setRelation('organisations', new Collection);

    expect(app(MiniUserMapperService::class)->toArray($user, new Request))->toBe([
        'id' => 42,
        'public_id' => '018f3a6c-0000-7000-8000-000000000042',
        'name' => 'Ada Lovelace',
        'email' => null,
    ]);
});

test('mini user mapper falls back to the id, never the hidden email, when name empty', function () {
    $withEmail = new User([
        'first_name' => '',
        'last_name' => '',
        'email' => 'anon@example.com',
    ]);
    $withEmail->id = 7;
    $withEmail->public_id = '018f3a6c-0000-7000-8000-000000000007';
    $withEmail->setRelation('organisations', new Collection);

    expect(app(MiniUserMapperService::class)->toArray($withEmail, new Request))->toBe([
        'id' => 7,
        'public_id' => '018f3a6c-0000-7000-8000-000000000007',
        'name' => '#7',
        'email' => null,
    ]);

    $bare = new User([
        'first_name' => '',
        'last_name' => '',
        'email' => null,
    ]);
    $bare->id = 9;
    $bare->public_id = '018f3a6c-0000-7000-8000-000000000009';
    $bare->setRelation('organisations', new Collection);

    expect(app(MiniUserMapperService::class)->toArray($bare, new Request))->toBe([
        'id' => 9,
        'public_id' => '018f3a6c-0000-7000-8000-000000000009',
        'name' => '#9',
        'email' => null,
    ]);
});
