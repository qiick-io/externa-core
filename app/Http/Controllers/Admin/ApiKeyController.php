<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ApiKeys\CreateApiKeyAction;
use App\Actions\ApiKeys\RevokeApiKeyAction;
use App\Data\Api\ApiKeyData;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreApiKeyRequest;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Resources\Admin\ApiKeyResource;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * Admin CRUD for project API keys used by the public CMS API.
 */
class ApiKeyController extends Controller
{
    use ValidatesListPerPageTrait;

    public function index(Request $request, TeamContextContract $teams, EffectivePermissionResolverService $permissions, OrganisationScopeService $organisations): Response
    {
        abort_unless(Gate::allows('viewAny', ApiKey::class), 403);
        $actor = $request->user();
        $teamId = $teams->currentId();
        $isInstanceAdmin = $actor instanceof User && $permissions->isSuperAdmin($actor);

        $keys = ApiKey::query()
            ->issuedKeys()
            ->when(! $isInstanceAdmin, fn ($query) => $query->where('organisation_id', $teamId))
            ->with(['role:id,name', 'owner:id,first_name,last_name,email,email_verified_at', 'ownerPrincipal.owner.user'])
            ->latest('id')
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        $roles = Role::query()
            ->where('name', '!=', RoleEnum::SuperAdmin->value)
            ->when(! $isInstanceAdmin, fn ($query) => $query->where('organisation_id', $teamId))
            ->orderBy('name')
            ->get(['id', 'name', 'is_system', 'is_assignable']);

        $owners = $organisations->restrict(User::query(), $actor instanceof User ? $actor : null)
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'email']);

        return Inertia::render('admin/api-keys/index', [
            'apiKeys' => ApiKeyResource::collection($keys),
            'roles' => $roles,
            'owners' => $owners->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]),
            'currentUserId' => $request->user()?->id,
            'plainTextKey' => $request->session()->pull('plain_text_api_key'),
        ]);
    }

    public function store(StoreApiKeyRequest $request, CreateApiKeyAction $createApiKeyAction): RedirectResponse
    {
        /** @var User $creator */
        $creator = $request->user();
        $issuedApiKey = $createApiKeyAction->execute(ApiKeyData::fromValidated($creator, $request->validated()));

        // Flash then redirect so index can pull the one-time secret into props
        $request->session()->flash('plain_text_api_key', $issuedApiKey->plainTextKey);

        return redirect()
            ->route('api-keys.index')
            ->with('success', __('API key created.'));
    }

    public function destroy(Request $request, ApiKey $apiKey, RevokeApiKeyAction $revokeApiKeyAction): RedirectResponse
    {
        abort_unless(Gate::allows('delete', $apiKey), 403);

        /** @var User $actor */
        $actor = $request->user();
        $revokeApiKeyAction->execute($apiKey, $actor);

        return redirect()
            ->route('api-keys.index')
            ->with('success', __('API key revoked.'));
    }
}
