<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreviewApiKeyAccessRequest;
use App\Models\User;
use App\Services\Api\ApiKeyEffectiveAccessService;
use Illuminate\Http\JsonResponse;

/** Show effective access for the current drawer fields without issuing a credential. */
final class PreviewApiKeyAccessController extends Controller
{
    public function __invoke(PreviewApiKeyAccessRequest $request, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        /** @var User $issuer */
        $issuer = $request->user();

        return response()->json(
            $effectiveAccess->preview($request->selection($issuer->id)),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
