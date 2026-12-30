<?php

declare(strict_types=1);

use App\Services\AppBuildService;

it('returns APP_BUILD from config when set', function (): void {
    config(['app.build' => 'abcdef0123456789']);

    expect(app(AppBuildService::class)->current())->toBe('abcdef0123456789');
});

it('returns null when no build is configured and no build.json exists', function (): void {
    config(['app.build' => null]);

    $buildPath = base_path('bootstrap/cache/build.json');

    if (is_file($buildPath)) {
        unlink($buildPath);
    }

    expect(app(AppBuildService::class)->current())->toBeNull();
});
