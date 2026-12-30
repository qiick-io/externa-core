<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\IdentityConfirmationResultRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Qiick\Access\StepUp\StepUpService;

/** Returns the provider result to the original browser session without including a proof in a URL. */
final class IdentityConfirmationCallbackController extends Controller
{
    public function complete(Request $request, StepUpService $stepUp): Response
    {
        $reference = $request->query('state');
        abort_unless(is_string($reference), 403);
        $result = $stepUp->verify($request, isCallback: true);
        $request->session()->forget(StepUpService::CALLBACK_PROOF);
        Cache::put($this->cacheKey($request, $reference), Crypt::encrypt([$result->status, $result->body]), StepUpService::FRESHNESS);

        return response(__('Identity confirmation finished. Return to your original tab.'), headers: [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function result(IdentityConfirmationResultRequest $request): JsonResponse
    {
        $attempt = $request->string('attempt')->toString();
        $pending = Cache::pull($this->cacheKey($request, $attempt));
        [$status, $body] = is_string($pending) ? Crypt::decrypt($pending) : [202, []];

        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }

    private function cacheKey(Request $request, string $attempt): string
    {
        return 'identity-confirmation:'.hash_hmac('sha256', $request->session()->getId().':'.$attempt, Crypt::getKey());
    }
}
