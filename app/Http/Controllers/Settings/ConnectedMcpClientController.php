<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Mcp\RevokeMcpClientAccessAction;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Mcp\ConnectedMcpClientService;
use App\Services\Mcp\McpOAuthClientAdminService;
use App\Services\Mcp\McpOAuthServerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Connected apps: personal MCP grants, plus an admin Clients tab for
 * MCP OAuth client administration when the viewer can manage API keys.
 */
class ConnectedMcpClientController extends Controller
{
    use ValidatesListPerPageTrait;

    public function index(
        Request $request,
        ConnectedMcpClientService $connectedClients,
        McpOAuthServerService $oauthServer,
        McpOAuthClientAdminService $adminService,
    ): Response {
        /** @var User $user */
        $user = $request->user();
        $canManageClients = $user->can(PermissionEnum::CanManageApiKeys->value);

        return Inertia::render('settings/connected-apps', [
            'connectedApps' => $connectedClients->activeGrantsFor($user, $this->validatedListPerPage($request)),
            'canManageClients' => $canManageClients,
            'clients' => $canManageClients ? $adminService->clients($this->validatedListPerPage($request)) : null,
            'blockedHosts' => $canManageClients ? $adminService->blockedHosts($this->validatedListPerPage($request)) : null,
            'isMcpOAuthEnabled' => $oauthServer->isEnabled(),
            'hasPassportKeys' => $canManageClients ? $oauthServer->hasPassportKeys() : false,
        ]);
    }

    public function destroy(Request $request, ApiKey $apiKey, RevokeMcpClientAccessAction $revokeMcpClientAccessAction): RedirectResponse
    {
        Gate::authorize('revokeGrant', $apiKey);

        /** @var User $user */
        $user = $request->user();
        $revokeMcpClientAccessAction->execute($apiKey, $user);

        return redirect()
            ->route('connected-apps.index')
            ->with('success', __(':name can no longer use this workspace.', ['name' => $apiKey->name]));
    }
}
