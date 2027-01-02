<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Mcp\BlockMcpOAuthClientAction;
use App\Actions\Mcp\BlockMcpOAuthRedirectHostAction;
use App\Actions\Mcp\UnblockMcpOAuthRedirectHostAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BlockMcpOAuthRedirectHostRequest;
use App\Http\Requests\Admin\BulkBlockMcpOAuthClientsRequest;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Models\OAuthBlockedRedirectHost;
use App\Models\User;
use App\Services\Mcp\McpOAuthClientAdminService;
use App\Services\Mcp\McpOAuthServerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passport\Client;

/**
 * Admin list of MCP OAuth clients and blocked redirect hosts (#815).
 */
class McpOAuthClientController extends Controller
{
    use ValidatesListPerPageTrait;

    public function index(
        Request $request,
        McpOAuthServerService $oauthServer,
        McpOAuthClientAdminService $adminService,
    ): Response {
        // The administration page stays reachable so integrations can be reviewed while OAuth is off.
        return Inertia::render('admin/mcp-oauth-clients/index', [
            'clients' => $adminService->clients($this->validatedListPerPage($request)),
            'blockedHosts' => $adminService->blockedHosts($this->validatedListPerPage($request)),
            'hasPassportKeys' => $oauthServer->hasPassportKeys(),
            'isMcpOAuthEnabled' => $oauthServer->isEnabled(),
        ]);
    }

    public function blockClient(
        Request $request,
        Client $client,
        BlockMcpOAuthClientAction $blockMcpOAuthClientAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $blockMcpOAuthClientAction->execute($client, $user);

        return back();
    }

    public function blockHost(
        BlockMcpOAuthRedirectHostRequest $request,
        BlockMcpOAuthRedirectHostAction $blockMcpOAuthRedirectHostAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $blockMcpOAuthRedirectHostAction->execute($request->string('host')->toString(), $user);

        return back();
    }

    public function unblockHost(
        Request $request,
        OAuthBlockedRedirectHost $blockedHost,
        UnblockMcpOAuthRedirectHostAction $unblockMcpOAuthRedirectHostAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $unblockMcpOAuthRedirectHostAction->execute($blockedHost, $user);

        return back();
    }

    public function bulkBlockClients(
        BulkBlockMcpOAuthClientsRequest $request,
        BlockMcpOAuthClientAction $blockMcpOAuthClientAction,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();

        foreach ($request->clientIds() as $clientId) {
            $client = Client::query()->find($clientId);

            if ($client instanceof Client && ! $client->revoked) {
                $blockMcpOAuthClientAction->execute($client, $user);
            }
        }

        return back();
    }
}
