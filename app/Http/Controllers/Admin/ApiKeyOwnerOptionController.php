<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\ApiKeyOwnerOptionsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Searches the accounts that can own an API key, for the owner picker of the API keys page. */
final class ApiKeyOwnerOptionController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function __invoke(Request $request, ApiKeyOwnerOptionsService $owners): JsonResponse
    {
        Gate::authorize('viewAny', ApiKey::class);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $search = $this->validatedSearch($request);
        // The administrator already responsible for a service key cannot replace themselves.
        $query = $owners->query($actor)->when($request->integer('except'), fn (Builder $query, int $userId) => $query->whereKeyNot($userId));

        if ($search !== '') {
            $like = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->whereAny(['first_name', 'last_name', 'email'], $like, "%{$search}%");
        }

        return response()->json($query->paginate($this->validatedListPerPage($request))->through(
            fn (User $owner): array => $owner->only(['id', 'first_name', 'last_name', 'email']),
        ));
    }
}
