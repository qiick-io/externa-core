<?php

declare(strict_types=1);

use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Services\Auth\SensitiveIdentityActionService;
use Illuminate\Support\Facades\Route;

it('registers shared confirmation on each sensitive route', function (): void {
    foreach (SensitiveIdentityActionService::PROTECTED as $name) {
        $route = Route::getRoutes()->getByName($name);
        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain(RequireSensitiveIdentityMiddleware::class);
    }
});
