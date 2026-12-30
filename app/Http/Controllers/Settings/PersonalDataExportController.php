<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Users\PersonalDataExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Download an authenticated member's own personal data directly to their browser. */
final class PersonalDataExportController extends Controller
{
    public function __invoke(Request $request, PersonalDataExportService $export): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active, 403);

        return response()->streamDownload(fn () => $export->write($user), 'personal-data.json', [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
