<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\File;
use App\Services\Settings\SettingsRepositoryService;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the public HTTPS PNG that transactional mail clients fetch for the header logo.
 *
 * Mail clients skip SVG and often skip WebP, and they fetch the image with no cookies.
 * A media record whose bytes are gone, or a private file, falls back to the shipped PNG.
 * JPEG and WebP logos are converted to PNG. The URL is rooted in the configured
 * application origin with the scheme forced to HTTPS, never in FILE_PUBLIC_URL_BASE.
 */
class MailLogoService
{
    /** Raster MIME types that can replace the shipped default mark. */
    private const array MAIL_SOURCE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * Absolute HTTPS URL of the mail header logo.
     */
    public function url(): string
    {
        $file = $this->usableLogoFile();

        if ($file === null) {
            return $this->publicHttpsUrl('/apple-touch-icon.png');
        }

        return $this->publicHttpsUrl('/mail/logo.png?v='.$file->id);
    }

    /**
     * PNG bytes of the uploaded logo, or of the shipped default when the file is unusable.
     */
    public function pngBytes(): string
    {
        $file = $this->usableLogoFile();

        if ($file !== null) {
            $sourceBytes = Storage::disk($file->disk)->get($file->storage_path);
            $pngBytes = is_string($sourceBytes) ? $this->pngFromRaster($sourceBytes) : null;

            if (is_string($pngBytes)) {
                return $pngBytes;
            }
        }

        return (string) file_get_contents(public_path('apple-touch-icon.png'));
    }

    /**
     * Public logo file whose bytes are still on disk and whose MIME can be delivered as PNG.
     */
    private function usableLogoFile(): ?File
    {
        $appearance = $this->settings->project(
            'appearance',
            config('settings.appearance.defaults', []),
        );
        $fileId = $appearance['project_logo'] ?? null;

        if (! is_numeric($fileId)) {
            return null;
        }

        $file = File::query()->find((int) $fileId);

        if (! $file instanceof File || ! $file->isFile() || $file->isEffectivelyPrivate()) {
            return null;
        }

        $mimeType = is_string($file->mime_type) ? strtolower($file->mime_type) : '';
        $storagePath = is_string($file->storage_path) ? $file->storage_path : '';

        if ($storagePath === '' || ! in_array($mimeType, self::MAIL_SOURCE_MIME_TYPES, true)) {
            return null;
        }

        return Storage::disk($file->disk)->exists($storagePath) ? $file : null;
    }

    /**
     * Convert PNG, JPEG or WebP bytes to PNG. Returns null when GD cannot read the source.
     */
    private function pngFromRaster(string $sourceBytes): ?string
    {
        $image = @imagecreatefromstring($sourceBytes);

        if (! $image instanceof GdImage) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $pngBytes = ob_get_clean();
        imagedestroy($image);

        return is_string($pngBytes) && $pngBytes !== '' ? $pngBytes : null;
    }

    /**
     * Root a path in the configured public origin and force the HTTPS scheme.
     */
    private function publicHttpsUrl(string $path): string
    {
        $origin = rtrim((string) config('app.url'), '/');

        if (str_starts_with($origin, 'http://')) {
            $origin = 'https://'.substr($origin, 7);
        } elseif (! str_starts_with($origin, 'https://')) {
            $origin = 'https://'.$origin;
        }

        return $origin.'/'.ltrim($path, '/');
    }
}
