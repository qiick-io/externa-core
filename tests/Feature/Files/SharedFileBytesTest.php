<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\User;
use App\Services\FileService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['files.default_disk' => 'assets']);
    Storage::fake('assets');
    Storage::fake('private_assets');
    Storage::fake('s3');
    $this->actingAs(User::factory()->create());
});

function uploadWithContent(string $name, string $content, ?int $parentId = null): File
{
    return app(FileService::class)->uploadFile(UploadedFile::fake()->createWithContent($name, $content), $parentId, 'assets');
}

/** The row, its current version and the disk agree, and the content is readable. */
function assertFileReadable(File $file, string $disk, string $content = 'same content'): void
{
    $file = File::query()->withTrashed()->findOrFail($file->id);

    expect($file->disk)->toBe($disk)
        ->and(Storage::disk($file->disk)->get($file->storage_path))->toBe($content);
}

test('moving a file to another disk keeps the bytes of an identical upload', function () {
    $staying = uploadWithContent('staying.txt', 'same content');
    $moving = uploadWithContent('moving.txt', 'same content');
    $oldPath = $moving->storage_path;

    app(FileService::class)->move($moving, null, 's3');
    assertFileReadable($staying, 'assets');
    assertFileReadable($moving, 's3');

    // The last file that leaves takes the old copy with it.
    app(FileService::class)->move($staying, null, 's3');
    assertFileReadable($staying, 's3');
    assertFileReadable($moving, 's3');
    Storage::disk('assets')->assertMissing($oldPath);
});

test('moving a file with an outdated version keeps every copy', function () {
    $staying = uploadWithContent('staying.txt', 'same content');
    $moving = uploadWithContent('moving.txt', 'same content');

    expect(fn () => app(FileService::class)->move($moving, null, 's3', Carbon::now()->subDay()))->toThrow(HttpResponseException::class);

    assertFileReadable($staying, 'assets');
    assertFileReadable($moving, 'assets');
    expect(Storage::disk('s3')->allFiles())->toBe([]);
});

test('an error after a committed move keeps the copy the file now uses', function () {
    $moving = uploadWithContent('moving.txt', 'same content');
    $this->mock(OutboundWebhookDispatcherService::class)->shouldReceive('dispatchFile')->andThrow(new RuntimeException('Queue down.'));

    expect(fn () => app(FileService::class)->move($moving, null, 's3'))->toThrow(RuntimeException::class, 'Queue down.');

    assertFileReadable($moving, 's3');
});

test('a failed copy leaves the file where it was', function () {
    $moving = uploadWithContent('moving.txt', 'same content');
    Storage::set('s3', Mockery::mock(Filesystem::class, ['put' => false]));

    expect(fn () => app(FileService::class)->move($moving, null, 's3'))->toThrow(RuntimeException::class, 'could not be copied');

    assertFileReadable($moving, 'assets');
});

test('changing visibility over HTTP keeps the bytes of an identical upload', function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(grantFilePermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanUpdateFileMetadata->value,
        PermissionEnum::CanDownloadFiles->value,
    ]));
    $public = uploadWithContent('public.txt', 'same content');
    $private = uploadWithContent('private.txt', 'same content');
    $oldPath = $private->storage_path;
    $setAccess = fn (File $file, string $access) => $this->patchJson(route('files.update', $file), ['access' => $access])->assertOk();
    $download = fn (File $file): string => $this->get(route('files.download', $file))->assertOk()->streamedContent();

    $setAccess($private, 'private');
    assertFileReadable($public, 'assets');
    assertFileReadable($private, 'private_assets');
    expect($download($public))->toBe('same content')->and($download($private))->toBe('same content');

    // The last public file that turns private leaves nothing on the public disk.
    $setAccess($public, 'private');
    assertFileReadable($public, 'private_assets');
    assertFileReadable($private, 'private_assets');
    Storage::disk('assets')->assertMissing($oldPath);

    $setAccess($private, 'public');
    assertFileReadable($public, 'private_assets');
    assertFileReadable($private, 'assets');
});

test('making a folder private moves every file in it and keeps an identical upload outside', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    $first = uploadWithContent('first.txt', 'same content', $folder->id);
    $second = uploadWithContent('second.txt', 'same content', $folder->id);
    $outside = uploadWithContent('outside.txt', 'same content');

    app(FileService::class)->updateMetadata($folder, ['access' => 'private']);

    assertFileReadable($first, 'private_assets');
    assertFileReadable($second, 'private_assets');
    assertFileReadable($outside, 'assets');
});

test('a file whose bytes are already missing can still change disk', function () {
    $broken = uploadWithContent('broken.txt', 'same content');
    Storage::disk('assets')->delete($broken->storage_path);

    app(FileService::class)->updateMetadata($broken, ['access' => 'private']);

    $broken->refresh();
    expect($broken->disk)->toBe('private_assets');
    // No empty file stands in for the missing one.
    Storage::disk('private_assets')->assertMissing($broken->storage_path);
});
