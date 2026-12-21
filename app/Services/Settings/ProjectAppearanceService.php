<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\ThemePresetEnum;
use App\Models\File;
use App\Services\Css\ContrastingForegroundService;
use App\Services\FileTransformService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves project appearance settings into public Inertia / Blade payloads.
 */
class ProjectAppearanceService
{
    /** File-pool MIME types come from the upload pipeline. Match them to the stored URL's suffix. */
    private const array BRANDING_MIME_TYPES = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'],
    ];

    public static function isBrandingImage(File $file): bool
    {
        $extension = strtolower(pathinfo($file->storage_path ?? '', PATHINFO_EXTENSION));

        return $file->isFile() && in_array($file->mime_type, self::BRANDING_MIME_TYPES[$extension] ?? [], true);
    }

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly FileTransformService $fileTransform,
        private readonly ThemePresetService $themePresets,
    ) {}

    /**
     * Raw appearance bag (file fields store File ids).
     *
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->settings->project(
            'appearance',
            config('settings.appearance.defaults', []),
        );
    }

    /**
     * Minimal public payload for login/shell chrome (no manage permission required).
     *
     * @return array{
     *     projectColor: string|null,
     *     projectColorDark: string|null,
     *     primaryForeground: string|null,
     *     primaryForegroundDark: string|null,
     *     logoUrl: string|null,
     *     logoDarkUrl: string|null,
     *     faviconUrl: string|null,
     *     defaultAppearance: string,
     *     themePreset: string,
     *     brandPassesAa: bool,
     *     aiOverrideApplied: bool,
     *     themeCss: array{
     *         light: array<string, string>,
     *         dark: array<string, string>,
     *         brandPrimary: string|null,
     *         brandPrimaryDark: string|null,
     *         brandPrimaryForeground: string|null,
     *         brandPrimaryDarkForeground: string|null
     *     }
     * }
     */
    public function shared(): array
    {
        $raw = $this->raw();
        $urls = $this->resolveFileUrls([
            'logo' => $raw['project_logo'] ?? null,
            'logoDark' => $raw['project_logo_dark'] ?? null,
            'favicon' => $raw['public_favicon'] ?? null,
        ]);

        $default = $raw['default_appearance'] ?? 'system';
        if (! in_array($default, ['system', 'light', 'dark'], true)) {
            $default = 'system';
        }

        $projectColor = is_string($raw['project_color'] ?? null) ? $raw['project_color'] : null;
        // Unset dark brand falls back to light (dual light/dark brand color).
        $projectColorDark = is_string($raw['project_color_dark'] ?? null)
            ? $raw['project_color_dark']
            : $projectColor;

        $themePreset = ThemePresetEnum::tryFromNullable(
            is_string($raw['theme_preset'] ?? null) ? $raw['theme_preset'] : null,
        )->value;

        $resolved = $this->themePresets->resolve(
            $themePreset,
            $projectColor,
            is_string($raw['project_color_dark'] ?? null) ? $raw['project_color_dark'] : null,
        );

        $primaryForeground = $resolved['brandPrimaryForeground']
            ?? ContrastingForegroundService::forHex($projectColor);
        $primaryForegroundDark = $resolved['brandPrimaryDarkForeground']
            ?? ContrastingForegroundService::forHex($projectColorDark);

        return [
            'projectColor' => $projectColor,
            'projectColorDark' => $projectColorDark,
            'primaryForeground' => $primaryForeground,
            'primaryForegroundDark' => $primaryForegroundDark,
            'logoUrl' => $urls['logo'],
            'logoDarkUrl' => $urls['logoDark'],
            'faviconUrl' => $urls['favicon'],
            'defaultAppearance' => $default,
            'themePreset' => $themePreset,
            'brandPassesAa' => $resolved['brandPassesAa'],
            'aiOverrideApplied' => $resolved['aiOverrideApplied'],
            'themeCss' => [
                'light' => $resolved['light'],
                'dark' => $resolved['dark'],
                'brandPrimary' => $resolved['brandPrimary'],
                'brandPrimaryDark' => $resolved['brandPrimaryDark'],
                'brandPrimaryForeground' => $resolved['brandPrimaryForeground'],
                'brandPrimaryDarkForeground' => $resolved['brandPrimaryDarkForeground'],
            ],
        ];
    }

    /**
     * Edit-form payload including file meta for pickers.
     *
     * @return array{
     *     theme_preset: string,
     *     project_color: string|null,
     *     project_color_dark: string|null,
     *     default_appearance: string,
     *     project_logo: array{id: int, name: string, url: string|null}|null,
     *     project_logo_dark: array{id: int, name: string, url: string|null}|null,
     *     public_favicon: array{id: int, name: string, url: string|null}|null,
     *     theme_presets: list<array{
     *         slug: string,
     *         name: string,
     *         aiOverride: bool,
     *         swatchLight: string,
     *         swatchDark: string
     *     }>,
     *     brand_passes_aa: bool
     * }
     */
    public function forEdit(): array
    {
        $raw = $this->raw();
        $files = $this->loadFiles([
            'project_logo' => $raw['project_logo'] ?? null,
            'project_logo_dark' => $raw['project_logo_dark'] ?? null,
            'public_favicon' => $raw['public_favicon'] ?? null,
        ]);

        $default = $raw['default_appearance'] ?? 'system';
        if (! in_array($default, ['system', 'light', 'dark'], true)) {
            $default = 'system';
        }

        $projectColor = is_string($raw['project_color'] ?? null) ? $raw['project_color'] : null;
        $projectColorDark = is_string($raw['project_color_dark'] ?? null) ? $raw['project_color_dark'] : null;
        $themePreset = ThemePresetEnum::tryFromNullable(
            is_string($raw['theme_preset'] ?? null) ? $raw['theme_preset'] : null,
        )->value;

        $resolved = $this->themePresets->resolve($themePreset, $projectColor, $projectColorDark);

        return [
            'theme_preset' => $themePreset,
            'project_color' => $projectColor,
            'project_color_dark' => $projectColorDark,
            'default_appearance' => $default,
            'project_logo' => $this->fileMeta($files->get($this->intOrNull($raw['project_logo'] ?? null))),
            'project_logo_dark' => $this->fileMeta($files->get($this->intOrNull($raw['project_logo_dark'] ?? null))),
            'public_favicon' => $this->fileMeta($files->get($this->intOrNull($raw['public_favicon'] ?? null))),
            'theme_presets' => $this->themePresets->catalog(),
            'theme_ai_override' => [
                'light' => config('theme-presets.ai_override_light', []),
                'dark' => config('theme-presets.ai_override_dark', []),
                'hue' => (float) config('theme-presets.ai_accent_hue', 306.0),
                'tolerance' => (float) config('theme-presets.ai_override_hue_tolerance', 30.0),
            ],
            'brand_passes_aa' => $resolved['brandPassesAa'],
        ];
    }

    public function defaultAppearance(): string
    {
        return $this->shared()['defaultAppearance'];
    }

    /**
     * Light-theme branding for transactional mail (reset / verify / MailMessage).
     *
     * The logo URL is a public absolute HTTPS PNG or JPEG that mail clients can fetch.
     * WebP and SVG stay in the UI. When no usable logo is stored, including after a
     * settings reset or when the media record outlives the file, the shipped
     * `apple-touch-icon.png` is used.
     *
     * @return array{
     *     name: string,
     *     logoUrl: string,
     *     primaryColor: string,
     *     primaryForeground: string
     * }
     */
    public function forMail(): array
    {
        $shared = $this->shared();
        $themeCss = $shared['themeCss'];
        $primary = is_string($shared['projectColor'] ?? null) && $shared['projectColor'] !== ''
            ? $shared['projectColor']
            : ($themeCss['light']['primary'] ?? '#0E7C86');
        $foreground = ContrastingForegroundService::forHex($primary) ?? ContrastingForegroundService::WHITE;

        return [
            'name' => app(ProjectSettingsService::class)->general()->displayName(),
            'logoUrl' => $this->mailLogoUrl(),
            'primaryColor' => $primary,
            'primaryForeground' => $foreground,
        ];
    }

    /**
     * Public HTTPS URL of the stored PNG or JPEG logo, or the shipped default PNG.
     */
    private function mailLogoUrl(): string
    {
        $fileId = $this->intOrNull($this->raw()['project_logo'] ?? null);
        $file = $fileId === null ? null : File::query()->find($fileId);

        if ($file instanceof File && $file->isFile() && ! $file->isEffectivelyPrivate()) {
            $mimeType = is_string($file->mime_type) ? strtolower($file->mime_type) : '';
            $storagePath = is_string($file->storage_path) ? $file->storage_path : '';
            $mailPath = $this->mailLogoPath($file);

            if (
                in_array($mimeType, ['image/png', 'image/jpeg'], true)
                && $storagePath !== ''
                && Storage::disk($file->disk)->exists($storagePath)
                && is_string($mailPath)
                && $mailPath !== ''
            ) {
                return $this->publicHttpsUrl($mailPath);
            }
        }

        return $this->publicHttpsUrl('/apple-touch-icon.png');
    }

    /**
     * App path of a public branding file, or null when mail cannot fetch it from APP_URL.
     *
     * Local disks are served by the app, so the path is kept and FILE_PUBLIC_URL_BASE's host
     * is discarded. A remote disk is used only when its public host is already APP_URL.
     */
    private function mailLogoPath(File $file): ?string
    {
        $diskConfig = config('filesystems.disks.'.$file->disk);

        if (! is_array($diskConfig)) {
            return null;
        }

        $diskUrl = $diskConfig['url'] ?? null;
        $storagePath = is_string($file->storage_path) ? $file->storage_path : '';

        if (! is_string($diskUrl) || $diskUrl === '' || $storagePath === '') {
            return null;
        }

        $driver = $diskConfig['driver'] ?? null;
        $diskHost = parse_url($diskUrl, PHP_URL_HOST);
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($driver !== 'local' && (! is_string($diskHost) || $diskHost !== $appHost)) {
            return null;
        }

        $basePath = parse_url($diskUrl, PHP_URL_PATH);
        $basePath = is_string($basePath) ? $basePath : '';

        return $this->pathWithoutAppUrlPrefix(
            rtrim($basePath, '/').'/'.ltrim($storagePath, '/'),
        );
    }

    /**
     * Root a path in the configured public HTTPS origin. Mail clients fetch this URL
     * with no cookies, so the host must be APP_URL, never FILE_PUBLIC_URL_BASE.
     *
     * The APP_URL path is applied here once. Disk URLs inherit that path from
     * FILE_PUBLIC_URL_BASE, so mailLogoPath strips it before this join.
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

    /**
     * Whether this file is currently assigned as a project logo, dark logo or favicon.
     */
    public function isAssignedBrandingFile(File $file): bool
    {
        $raw = $this->raw();

        foreach (['project_logo', 'project_logo_dark', 'public_favicon'] as $appearanceKey) {
            if ($this->intOrNull($raw[$appearanceKey] ?? null) === $file->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Disk URLs copy the APP_URL path. Strip it so publicHttpsUrl can add APP_URL once.
     */
    private function pathWithoutAppUrlPrefix(string $diskPath): string
    {
        $appPath = parse_url((string) config('app.url'), PHP_URL_PATH);
        $prefix = is_string($appPath) ? rtrim($appPath, '/') : '';

        if ($prefix === '' || $prefix === '/') {
            return $diskPath;
        }

        if ($diskPath === $prefix || str_starts_with($diskPath, $prefix.'/')) {
            $relativePath = substr($diskPath, strlen($prefix));

            return $relativePath === '' ? '/' : $relativePath;
        }

        return $diskPath;
    }

    /**
     * @param  array<string, mixed>  $idsByKey
     * @return array<string, string|null>
     */
    private function resolveFileUrls(array $idsByKey): array
    {
        $files = $this->loadFiles($idsByKey);
        $urls = [];

        foreach ($idsByKey as $key => $id) {
            $file = $files->get($this->intOrNull($id));
            $urls[$key] = $file instanceof File && self::isBrandingImage($file) ? $this->fileTransform->publicUrl($file) : null;
        }

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $idsByKey
     * @return Collection<int, File>
     */
    private function loadFiles(array $idsByKey): Collection
    {
        $ids = collect($idsByKey)
            ->map(fn (mixed $id): ?int => $this->intOrNull($id))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return collect();
        }

        return File::query()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * @return array{id: int, name: string, url: string|null}|null
     */
    private function fileMeta(?File $file): ?array
    {
        if ($file === null) {
            return null;
        }

        return [
            'id' => $file->id,
            'name' => $file->name,
            'url' => self::isBrandingImage($file) ? $this->fileTransform->publicUrl($file) : null,
        ];
    }

    private function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }
}
