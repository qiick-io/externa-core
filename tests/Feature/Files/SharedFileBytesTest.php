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
use Illuminate\Support\Facades\DB;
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

test('permanently deleting one upload keeps the bytes of an identical one', function () {
    $older = uploadWithContent('older.txt', 'same content');
    $newer = uploadWithContent('newer.txt', 'same content');
    expect($newer->storage_path)->toBe($older->storage_path);

    app(FileService::class)->forceDelete($newer);
    Storage::disk('assets')->assertExists($older->storage_path);
    expect(Storage::disk('assets')->get($older->storage_path))->toBe('same content');

    app(FileService::class)->forceDelete($older);
    Storage::disk('assets')->assertMissing($older->storage_path);
});

test('an identical upload in the trash still counts as a user of the bytes', function () {
    $trashed = uploadWithContent('trashed.txt', 'same content');
    $deleted = uploadWithContent('deleted.txt', 'same content');
    $trashed->delete();

    app(FileService::class)->forceDelete($deleted);

    Storage::disk('assets')->assertExists($trashed->storage_path);
});

test('an earlier version of another file still counts as a user of the bytes', function () {
    $deleted = uploadWithContent('deleted.txt', 'same content');
    $replaced = uploadWithContent('replaced.txt', 'same content');
    app(FileService::class)->replaceFile($replaced, UploadedFile::fake()->createWithContent('replaced.txt', 'new content'));

    app(FileService::class)->forceDelete($deleted);

    Storage::disk('assets')->assertExists($deleted->storage_path);
});

test('a folder that holds every user of the bytes removes them', function () {
    $folder = app(FileService::class)->createFolder('Shared');
    $first = uploadWithContent('first.txt', 'same content', $folder->id);
    uploadWithContent('second.txt', 'same content', $folder->id);

    app(FileService::class)->forceDelete($folder);

    expect(File::query()->withTrashed()->exists())->toBeFalse();
    Storage::disk('assets')->assertMissing($first->storage_path);
});

test('a rolled back delete keeps the bytes', function () {
    $file = uploadWithContent('file.txt', 'content');

    expect(fn () => DB::transaction(function () use ($file): void {
        app(FileService::class)->forceDelete($file);

        throw new RuntimeException('Rolled back.');
    }))->toThrow(RuntimeException::class);

    expect(File::query()->whereKey($file->id)->exists())->toBeTrue();
    Storage::disk('assets')->assertExists($file->storage_path);
});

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

/** A private folder, with 'same content' already uploaded next to it by a public file. */
function publicFileAndPrivateFolder(): array
{
    $folder = app(FileService::class)->createFolder('Vault');
    app(FileService::class)->updateMetadata($folder, ['access' => 'private']);

    return [uploadWithContent('public.txt', 'same content'), $folder->fresh()];
}

function uploadInChunks(string $content, ?int $parentId, ?Closure $beforeComplete = null): File
{
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', strlen($content), 1, 'text/plain', $parentId, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', $content));
    $beforeComplete?->__invoke();

    return $service->completeChunkUpload($upload->upload_id);
}

/** Only the public file is on the public disk, and it takes the bytes with it when it goes. */
function assertPrivateCopyIsSeparate(File $public, File $private): void
{
    assertFileReadable($private, 'private_assets');
    assertFileReadable($public, 'assets');
    expect(Storage::disk('assets')->allFiles())->toBe([$public->storage_path])
        ->and($private->currentVersion()->sole()->disk)->toBe('private_assets');

    app(FileService::class)->updateMetadata($public->fresh(), ['access' => 'private']);
    expect(Storage::disk('assets')->allFiles())->toBe([]);
    assertFileReadable($private, 'private_assets');
}

test('a private upload never shares the bytes of a public file', function () {
    [$public, $folder] = publicFileAndPrivateFolder();

    assertPrivateCopyIsSeparate($public, uploadWithContent('private.txt', 'same content', $folder->id));
});

test('a private chunked upload never shares the bytes of a public file', function () {
    [$public, $folder] = publicFileAndPrivateFolder();

    assertPrivateCopyIsSeparate($public, uploadInChunks('same content', $folder->id));
});

test('a chunked upload follows a folder that became private meanwhile', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    $file = uploadInChunks('same content', $folder->id, fn () => app(FileService::class)->updateMetadata($folder, ['access' => 'private']));

    assertFileReadable($file, 'private_assets');
    expect(Storage::disk('assets')->allFiles())->toBe([]);
});

test('replacing a private file never shares the bytes of a public one', function () {
    [$public, $folder] = publicFileAndPrivateFolder();
    $private = uploadWithContent('private.txt', 'other content', $folder->id);

    $replaced = app(FileService::class)->replaceFile($private, UploadedFile::fake()->createWithContent('private.txt', 'same content'));

    assertPrivateCopyIsSeparate($public, $replaced);
});

test('replacing a private file left on the public disk moves it off that disk', function () {
    $private = uploadWithContent('private.txt', 'old secret');
    $private->forceFill(['access' => 'private'])->save();

    $replaced = app(FileService::class)->replaceFile($private, UploadedFile::fake()->createWithContent('private.txt', 'new secret'));

    assertFileReadable($replaced, 'private_assets', 'new secret');
    expect(Storage::disk('assets')->allFiles())->toBe([]);
});

test('a public upload does not reuse the bytes of a private file', function () {
    [, $folder] = publicFileAndPrivateFolder();
    uploadWithContent('private.txt', 'secret first', $folder->id);

    assertFileReadable(uploadWithContent('public-later.txt', 'secret first'), 'assets', 'secret first');
});

test('identical private uploads still share their bytes', function () {
    [, $folder] = publicFileAndPrivateFolder();
    $first = uploadWithContent('first.txt', 'same content', $folder->id);

    expect(uploadWithContent('second.txt', 'same content', $folder->id)->storage_path)->toBe($first->storage_path);
});

test('a copy into a private folder leaves the public disk', function () {
    [$public, $folder] = publicFileAndPrivateFolder();

    assertPrivateCopyIsSeparate($public, app(FileService::class)->copy($public->load('tags'), $folder->id));
});
