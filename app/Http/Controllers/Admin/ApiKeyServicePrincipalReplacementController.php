<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ApiKeys\ReplaceApiKeyServicePrincipalAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplaceApiKeyServicePrincipalRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/** Previews the service-key impact and accepts confirmation of the reviewed snapshot. */
final class ApiKeyServicePrincipalReplacementController extends Controller
{
    public function __invoke(ReplaceApiKeyServicePrincipalRequest $request, string $servicePrincipal, ReplaceApiKeyServicePrincipalAction $replace): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return response()->json($replace->execute($actor, $servicePrincipal, $request->integer('root_user_id'), $request->validated('confirmation')));
    }
}
