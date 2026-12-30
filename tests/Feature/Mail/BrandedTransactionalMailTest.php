<?php

use App\Enums\FileTypeEnum;
use App\Models\File;
use App\Models\User;
use App\Notifications\FileZipReadyNotification;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * @return array{logo: File, logoUrl: string}
 */
function seedMailBrandingAppearance(string $projectName = 'Externa Brand', string $color = '#c45c26'): array
{
    $repository = app(SettingsRepositoryService::class);
    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'name' => $projectName,
    ]);

    Storage::fake('assets');
    Storage::disk('assets')->put('branding/mail-logo.png', 'png-bytes');

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'mail-logo.png',
        'path' => '/mail-logo.png',
        'disk' => 'assets',
        'storage_path' => 'branding/mail-logo.png',
        'mime_type' => 'image/png',
    ]);

    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_color' => $color,
        'project_logo' => $logo->id,
    ]);

    $origin = rtrim((string) config('app.url'), '/');
    $origin = str_starts_with($origin, 'http://') ? 'https://'.substr($origin, 7) : $origin;
    $logoUrl = $origin.'/storage/assets/'.$logo->storage_path;

    return ['logo' => $logo, 'logoUrl' => $logoUrl];
}

test('password reset mail HTML uses project logo color and name', function () {
    $brand = seedMailBrandingAppearance();
    $user = User::factory()->create();

    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain($brand['logoUrl'])
        ->toContain('#c45c26')
        ->toContain('Externa Brand')
        ->toContain('height: auto')
        ->toContain('max-height: 75px')
        ->toContain('max-width: 180px')
        ->not->toContain('width="75"')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('verify email HTML uses project branding without Laravel logo', function () {
    $brand = seedMailBrandingAppearance('Verify Co', '#112233');
    $user = User::factory()->unverified()->create();

    $html = (new VerifyEmail)->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain($brand['logoUrl'])
        ->toContain('#112233')
        ->toContain('Verify Co')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('mail falls back to mark v3 teal when project color unset', function () {
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'name' => 'Default Teal Project',
    ]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_color' => null,
        'project_logo' => null,
    ]);

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('Default Teal Project')
        ->toContain('#0E7C86');
});

test('mail falls back to the shipped PNG logo when no logo is stored', function () {
    config(['app.url' => 'http://externa.test']);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'name' => 'Text Only Project',
    ]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_color' => '#00aa55',
        'project_logo' => null,
    ]);

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('Text Only Project')
        ->toContain('#00aa55')
        ->toContain('class="logo"')
        ->toContain('https://externa.test/apple-touch-icon.png')
        ->not->toContain('laravel.com/img/notification-logo');
});

test('mail uses an uploaded JPEG logo that is still on disk', function () {
    $repository = app(SettingsRepositoryService::class);
    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'name' => 'Jpeg Logo Project',
    ]);

    Storage::fake('assets');
    Storage::disk('assets')->put('branding/mail-logo.jpg', 'jpeg-bytes');

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'mail-logo.jpg',
        'path' => '/mail-logo.jpg',
        'disk' => 'assets',
        'storage_path' => 'branding/mail-logo.jpg',
        'mime_type' => 'image/jpeg',
    ]);

    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_color' => '#00aa55',
        'project_logo' => $logo->id,
    ]);

    $origin = rtrim((string) config('app.url'), '/');
    $origin = str_starts_with($origin, 'http://') ? 'https://'.substr($origin, 7) : $origin;

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain($origin.'/storage/assets/'.$logo->storage_path)
        ->not->toContain('/apple-touch-icon.png');
});

test('mail roots an uploaded logo in the public APP_URL when the file URL base is an internal host', function () {
    config([
        'app.url' => 'https://externa.test',
        'filesystems.disks.assets.url' => 'http://internal.externa/storage/assets',
    ]);
    seedMailBrandingAppearance();

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('https://externa.test/storage/assets/branding/mail-logo.png')
        ->not->toContain('internal.externa');
});

test('mail logo URL keeps an APP_URL path prefix once', function () {
    config([
        'app.url' => 'https://externa.test/externa',
        'filesystems.disks.assets.url' => 'http://internal.externa/externa/storage/assets',
    ]);
    seedMailBrandingAppearance();

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('https://externa.test/externa/storage/assets/branding/mail-logo.png')
        ->not->toContain('/externa/externa/')
        ->not->toContain('internal.externa');
});

test('mail falls back to the shipped PNG logo when the stored logo is SVG or WebP', function () {
    $repository = app(SettingsRepositoryService::class);
    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'name' => 'Svg Logo Project',
    ]);

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'mail-logo.svg',
        'path' => '/mail-logo.svg',
        'disk' => 'assets',
        'storage_path' => 'branding/mail-logo.svg',
        'mime_type' => 'image/svg+xml',
    ]);

    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_color' => '#00aa55',
        'project_logo' => $logo->id,
    ]);

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('/apple-touch-icon.png')
        ->not->toContain('mail-logo.svg');

    Storage::fake('assets');
    Storage::disk('assets')->put('branding/mail-logo.webp', 'webp-bytes');
    $webp = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'mail-logo.webp',
        'path' => '/mail-logo.webp',
        'disk' => 'assets',
        'storage_path' => 'branding/mail-logo.webp',
        'mime_type' => 'image/webp',
    ]);
    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_logo' => $webp->id,
    ]);

    expect((new ResetPassword('test-token'))->toMail($user)->render()->toHtml())
        ->toContain('/apple-touch-icon.png')
        ->not->toContain('mail-logo.webp');
});

test('mail falls back to the shipped PNG logo when the media record outlives the file', function () {
    Storage::fake('assets');
    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'missing.png',
        'path' => '/missing.png',
        'disk' => 'assets',
        'storage_path' => 'branding/missing.png',
        'mime_type' => 'image/png',
    ]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', [
        'project_logo' => $logo->id,
    ]);

    $user = User::factory()->create();
    $html = (new ResetPassword('test-token'))->toMail($user)->render()->toHtml();

    expect($html)
        ->toContain('/apple-touch-icon.png')
        ->not->toContain('branding/missing.png');
});

test('database notifications stay unaffected by mail branding', function () {
    Notification::fake();

    $user = User::factory()->create();
    seedMailBrandingAppearance();

    $notification = new FileZipReadyNotification(
        jobId: 'job-1',
        downloadUrl: 'https://example.test/zip',
        expiresAt: now()->addHour()->toIso8601String(),
        fileCount: 2,
        zipBytes: 100,
    );

    expect($notification->via($user))->not->toContain('mail');

    $user->notify($notification);

    Notification::assertSentTo($user, FileZipReadyNotification::class);
});
