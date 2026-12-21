<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MailLogoService;
use Illuminate\Http\Response;

/**
 * Serves the transactional-mail header logo as a public PNG.
 *
 * Mail clients fetch this URL with no cookies. JPEG and WebP uploads are converted
 * here so the response is always image/png.
 */
class MailLogoController extends Controller
{
    public function __invoke(MailLogoService $mailLogo): Response
    {
        return response($mailLogo->pngBytes(), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
