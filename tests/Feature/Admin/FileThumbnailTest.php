<?php

declare(strict_types=1);

use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Services\FileTransformService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function grantThumbnailPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-file-thumbnail-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    Storage::fake('assets');
    Storage::fake('private_assets');
});

test('guests cannot request file thumbnails', function () {
    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'photo.jpg',
        'path' => '/photo.jpg',
        'disk' => 'assets',
        'storage_path' => '2026/07/photo.jpg',
        'mime_type' => 'image/jpeg',
    ]);

    $this->get(route('files.thumbnail', $file))->assertRedirect(route('login'));
});

test('users without show-files permission cannot request thumbnails', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'photo.jpg',
        'path' => '/photo.jpg',
        'disk' => 'assets',
        'storage_path' => '2026/07/photo.jpg',
        'mime_type' => 'image/jpeg',
    ]);

    $this->get(route('files.thumbnail', $file))->assertForbidden();
});

test('image thumbnail endpoint returns a cached image and creates the transform file', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
    ]);
    $this->actingAs($user);

    $upload = UploadedFile::fake()->image('hero.png', 640, 480);

    $created = $this->postJson(route('files.upload'), [
        'file' => $upload,
    ])->assertCreated();

    $fileId = $created->json('id');
    expect($created->json('thumbnail_url'))->toBe(route('files.thumbnail', ['file' => $fileId]));
    expect($created->json('url'))->not->toBeNull();

    $file = File::query()->findOrFail($fileId);

    $response = $this->get(route('files.thumbnail', $file));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('image/');

    $cachePath = app(FileTransformService::class)->ensureThumbnail($file);
    Storage::disk('private_assets')->assertExists($cachePath);
});

test('non-image files cannot request thumbnails', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->actingAs($user);

    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'notes.txt',
        'path' => '/notes.txt',
        'disk' => 'assets',
        'storage_path' => '2026/07/notes.txt',
        'mime_type' => 'text/plain',
    ]);

    Storage::disk('assets')->put($file->storage_path, 'hello');

    $this->get(route('files.thumbnail', $file))->assertStatus(422);
});

test('the non-image guard runs before thumbnail query validation', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->actingAs($user);

    $file = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'notes.txt',
        'path' => '/notes.txt',
        'disk' => 'assets',
        'storage_path' => '2026/07/notes.txt',
        'mime_type' => 'text/plain',
    ]);

    $this->getJson(route('files.thumbnail', ['file' => $file, 'size' => 'not-a-number']))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Thumbnails are only available for image files.')
        ->assertJsonMissingPath('errors');
});

test('file list resource includes thumbnail_url for images and null for other files', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->actingAs($user);

    $image = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'cover.jpg',
        'path' => '/cover.jpg',
        'disk' => 'assets',
        'storage_path' => '2026/07/cover.jpg',
        'mime_type' => 'image/jpeg',
        'hash' => 'abc',
    ]);

    $document = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'brief.pdf',
        'path' => '/brief.pdf',
        'disk' => 'assets',
        'storage_path' => '2026/07/brief.pdf',
        'mime_type' => 'application/pdf',
    ]);

    $response = $this->getJson(route('files.list'));

    $response->assertOk();

    $rows = collect($response->json('data'));
    $imageRow = $rows->firstWhere('id', $image->id);
    $documentRow = $rows->firstWhere('id', $document->id);

    expect($imageRow['thumbnail_url'])->toBe(route('files.thumbnail', $image));
    expect($imageRow['url'])->not->toBeNull();
    expect($documentRow['thumbnail_url'])->toBeNull();
    expect($documentRow['url'])->not->toBeNull();
});

test('thumbnail endpoint honors a larger size for grid covers', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
    ]);
    $this->actingAs($user);

    $created = $this->postJson(route('files.upload'), [
        'file' => UploadedFile::fake()->image('grid-source.png', 900, 700),
    ])->assertCreated();

    $file = File::query()->findOrFail($created->json('id'));

    $response = $this->get(route('files.thumbnail', ['file' => $file, 'size' => 512]));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('image/');

    $cachePath = app(FileTransformService::class)->ensureThumbnail($file, 512);
    Storage::disk('private_assets')->assertExists($cachePath);
});

test('thumbnail endpoint honors a named transform preset key', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
        PermissionEnum::CanManageProjectSettings->value,
    ]);
    $this->actingAs($user);

    app(SettingsRepositoryService::class)->setMany(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        [
            'allowed_transformations' => ['thumbnail'],
            'preset_transformations' => [[
                'key' => 'card',
                'fit' => 'cover',
                'width' => 200,
                'height' => 120,
                'quality' => 80,
                'without_enlargement' => true,
                'format' => 'png',
            ]],
        ],
    );

    $created = $this->postJson(route('files.upload'), [
        'file' => UploadedFile::fake()->image('card-source.png', 400, 300),
    ])->assertCreated();

    $file = File::query()->findOrFail($created->json('id'));

    $response = $this->get(route('files.thumbnail', ['file' => $file, 'key' => 'card']));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('image/png');

    $cachePath = app(FileTransformService::class)->ensureTransform($file, key: 'card');
    Storage::disk('private_assets')->assertExists($cachePath);
    expect($cachePath)->toEndWith('.png');
});

test('replacing an image clears cached thumbnails for the previous storage path', function () {
    $user = grantThumbnailPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
        PermissionEnum::CanReplaceFiles->value,
    ]);
    $this->actingAs($user);

    $created = $this->postJson(route('files.upload'), [
        'file' => UploadedFile::fake()->image('before.png', 320, 240),
    ])->assertCreated();

    $file = File::query()->findOrFail($created->json('id'));
    $this->get(route('files.thumbnail', $file))->assertOk();

    $oldCachePath = app(FileTransformService::class)->ensureThumbnail($file);
    Storage::disk('private_assets')->assertExists($oldCachePath);

    $this->postJson(route('files.replace', $file), [
        'file' => UploadedFile::fake()->image('before.png', 400, 300),
    ])->assertOk();

    Storage::disk('private_assets')->assertMissing($oldCachePath);
});

test('images declaring more pixels than the cap are refused before decoding', function () {
    $image = imagecreatetruecolor(1, 1);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();

    // Rewrite the IHDR header to declare a 20000×20000 canvas while the payload stays tiny.
    $header = 'IHDR'.pack('NN', 20_000, 20_000).substr($png, 24, 5);
    $bomb = substr($png, 0, 12).$header.pack('N', crc32($header)).substr($png, 33);

    expect(getimagesizefromstring($bomb))->toMatchArray([0 => 20_000, 1 => 20_000]);

    expect(fn () => app(FileTransformService::class)->encodePreviewFromBinary($bomb))
        ->toThrow(RuntimeException::class, 'Image dimensions are too large to transform.');
});
