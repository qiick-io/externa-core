<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Mcp\UpdateMcpOAuthSettingAction;
use App\Http\Requests\Settings\UpdateMcpOAuthSettingRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

final class McpOAuthSettingsController
{
    public function __invoke(UpdateMcpOAuthSettingRequest $request, UpdateMcpOAuthSettingAction $update): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $update->execute($actor, $request->boolean('isEnabled'));

        return to_route('project.integrations.edit');
    }
}
