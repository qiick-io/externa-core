<?php

declare(strict_types=1);

use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Uploads\UploadAllowlistService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    Storage::fake('assets');
    app(SettingsRepositoryService::class)->setMany(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        ['upload_allow_svg' => true],
    );
    app()->forgetInstance(ProjectSettingsService::class);
    app()->forgetInstance(UploadAllowlistService::class);
});

test('replacing an assigned legacy branding file with SVG is refused even when the media pool allows SVG', function () {
    $user = grantFilePermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanReplaceFiles->value,
    ]);
    $this->actingAs($user);

    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
    Storage::disk('assets')->put('legacy-logo.svg', $svg);

    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'legacy-logo.svg',
        'path' => '/legacy-logo.svg',
        'disk' => 'assets',
        'storage_path' => 'legacy-logo.svg',
        'size' => strlen($svg),
        'mime_type' => 'image/svg+xml',
        'extension' => 'svg',
        'hash' => hash('sha256', $svg),
    ]);

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'appearance',
        'project_logo',
        $file->id,
    );

    $this->postJson(route('files.replace', $file), [
        'file' => UploadedFile::fake()->createWithContent('legacy-logo.svg', $svg.'<!-- replaced -->'),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['file']);

    expect($file->fresh()->hash)->toBe(hash('sha256', $svg));
});

test('replacing an unassigned SVG file stays allowed when the media pool allows SVG', function () {
    $user = grantFilePermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanReplaceFiles->value,
    ]);
    $this->actingAs($user);

    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
    $replacement = $svg.'<!-- pool -->';
    Storage::disk('assets')->put('icon.svg', $svg);

    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'icon.svg',
        'path' => '/icon.svg',
        'disk' => 'assets',
        'storage_path' => 'icon.svg',
        'size' => strlen($svg),
        'mime_type' => 'image/svg+xml',
        'extension' => 'svg',
        'hash' => hash('sha256', $svg),
    ]);

    $this->postJson(route('files.replace', $file), [
        'file' => UploadedFile::fake()->createWithContent('icon.svg', $replacement),
    ])->assertOk();

    expect($file->fresh()->hash)->toBe(hash('sha256', $replacement));
});
