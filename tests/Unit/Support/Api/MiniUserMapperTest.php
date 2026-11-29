<?php

use App\Models\User;
use App\Services\Api\MiniUserMapperService;
use Illuminate\Http\Request;

test('mini user mapper returns null for missing user', function () {
    expect(app(MiniUserMapperService::class)->toArray(null, new Request))->toBeNull();
});

test('mini user mapper maps id and name and hides the email from a caller who cannot list users', function () {
    $user = new User([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
    ]);
    $user->id = 42;

    expect(app(MiniUserMapperService::class)->toArray($user, new Request))->toBe([
        'id' => 42,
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

    expect(app(MiniUserMapperService::class)->toArray($withEmail, new Request))->toBe([
        'id' => 7,
        'name' => '#7',
        'email' => null,
    ]);
});
