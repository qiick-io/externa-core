<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('matches record routes only when the identifier is numeric', function (string $method, string $path): void {
    $routes = Route::getRoutes();
    $valid = Request::create(str_replace('{identifier}', '00123', $path), $method);
    $invalid = Request::create(str_replace('{identifier}', 'invalid-id', $path), $method);

    expect($routes->match($valid)->parameters())->toContain('00123')
        ->and(fn () => $routes->match($invalid))->toThrow(NotFoundHttpException::class);
})->with([
    'API key rotation' => ['POST', '/settings/api-keys/{identifier}/rotate'],
    'API key revocation' => ['DELETE', '/settings/api-keys/{identifier}'],
    'connected app revocation' => ['DELETE', '/settings/connected-apps/{identifier}'],
    'file binding' => ['GET', '/files/{identifier}/download'],
    'file restore' => ['POST', '/files/{identifier}/restore'],
    'group binding' => ['PUT', '/groups/{identifier}'],
    'role duplication' => ['POST', '/settings/roles/{identifier}/duplicate'],
    'role edit' => ['GET', '/settings/roles/{identifier}/edit'],
    'role update' => ['PUT', '/settings/roles/{identifier}'],
    'role deletion' => ['DELETE', '/settings/roles/{identifier}'],
    'legacy role edit redirect' => ['GET', '/roles/{identifier}/edit'],
    'permission update' => ['PUT', '/settings/permissions/{identifier}'],
    'permission deletion' => ['DELETE', '/settings/permissions/{identifier}'],
    'pending tool call approval' => ['POST', '/settings/pending-tool-calls/{identifier}/approve'],
    'pending tool call rejection' => ['POST', '/settings/pending-tool-calls/{identifier}/reject'],
    'collection item' => ['PUT', '/collections/1/items/{identifier}'],
    'collection field' => ['PATCH', '/collections/1/fields/{identifier}'],
    'item revision' => ['POST', '/collections/1/items/2/revisions/{identifier}/restore'],
    'item chat message' => ['PATCH', '/collections/1/items/2/chat/{identifier}'],
    'API collection item' => ['GET', '/api/v1/collections/articles/items/{identifier}'],
]);

it('still binds users by numeric ID and public UUID', function (): void {
    $user = User::factory()->create();

    expect((new User)->resolveRouteBinding((string) $user->id)?->is($user))->toBeTrue()
        ->and((new User)->resolveRouteBinding($user->public_id)?->is($user))->toBeTrue();
});

it('rejects malformed user route identifiers before a lookup', function (): void {
    $this->expectsDatabaseQueryCount(0);

    expect(fn () => (new User)->resolveRouteBinding('invalid-id'))->toThrow(ModelNotFoundException::class);
});
