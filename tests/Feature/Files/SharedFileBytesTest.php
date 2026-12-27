<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\User;
use App\Services\Files\FileEffectiveAccessService;
use App\Services\FileService;
use App\Services\FileTransformService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['files.default_disk' => 'assets']);
    Storage::fake('assets');
    Storage::fake('private_assets');
    Storage::fake('s3');
    $this->actingAs(User::factory()->create());
});

/** Replaces a fake disk by one that refuses the given operation. */
function failingDisk(string $disk, string $operation): void
{
    $failing = Mockery::mock(Storage::disk($disk))->makePartial();
    $failing->shouldReceive($operation)->andReturn(false);
    Storage::set($disk, $failing);
}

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
    failingDisk('s3', 'put');

    expect(fn () => app(FileService::class)->move($moving, null, 's3'))->toThrow(RuntimeException::class, 'could not be written');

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

test('a file whose bytes are missing keeps its place, and picks up bytes restored on the private disk', function () {
    $broken = uploadWithContent('broken.txt', 'same content');
    Storage::disk('assets')->delete($broken->storage_path);

    $updated = app(FileService::class)->updateMetadata($broken, ['access' => 'private']);
    expect($updated->isEffectivelyPrivate())->toBeTrue()->and($updated->disk)->toBe('assets');
    expect(Storage::disk('private_assets')->allFiles())->toBe([]);
    $this->artisan('externa:migrate-private-files-disk')->expectsOutputToContain('bytes are missing')->assertSuccessful();

    // The operator restores it under the same path, but never on the public disk.
    Storage::disk('private_assets')->put($broken->storage_path, 'same content');
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    assertFileReadable($broken, 'private_assets');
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

function setAccess(File $file, ?string $access): File
{
    return app(FileService::class)->updateMetadata($file->fresh(), ['access' => $access]);
}

/** @return list<string> what an operator can still find and remove later */
function obsoletePaths(): array
{
    return FileVersion::query()->whereNull('file_id')->pluck('storage_path')->all();
}

test('a copy of a private file stays private wherever it goes', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    setAccess($folder, 'private');
    $inherited = uploadWithContent('inherited.txt', 'secret one', $folder->id);
    $explicit = uploadWithContent('explicit.txt', 'secret two');
    setAccess($explicit, 'private');
    $public = app(FileService::class)->createFolder('Public');

    foreach ([[$inherited, 'secret one'], [$explicit, 'secret two']] as [$source, $content]) {
        $copy = app(FileService::class)->copy($source->fresh(), $public->id);
        expect($copy->access?->value)->toBe('private');
        assertFileReadable($copy, 'private_assets', $content);
    }

    expect(Storage::disk('assets')->allFiles())->toBe([]);
});

test('a deep copy keeps private folders and files private', function () {
    $root = app(FileService::class)->createFolder('Root');
    $vault = app(FileService::class)->createFolder('Vault', $root->id);
    setAccess($vault, 'private');
    uploadWithContent('open.txt', 'open', $root->id);
    uploadWithContent('secret.txt', 'secret', $vault->id);

    $copy = app(FileService::class)->copy($root->fresh());

    $files = File::query()->where('path', 'like', $copy->path.'/%')->where('type', 'file')->get()->keyBy(fn (File $file): string => Storage::disk($file->disk)->get($file->storage_path));
    expect($files['open']->disk)->toBe('assets')->and($files['secret']->disk)->toBe('private_assets')
        ->and($files['secret']->isEffectivelyPrivate())->toBeTrue();

    // Copying only the vault out of its parent keeps it private as well.
    expect(app(FileService::class)->copy($vault->fresh(), $root->id)->isEffectivelyPrivate())->toBeTrue();
});

test('a failed deep copy leaves neither rows nor bytes', function () {
    $root = app(FileService::class)->createFolder('Root');
    uploadWithContent('open.txt', 'open', $root->id);
    $secret = uploadWithContent('secret.txt', 'secret', $root->id);
    setAccess($secret, 'private');
    $before = [File::query()->count(), Storage::disk('assets')->allFiles(), Storage::disk('private_assets')->allFiles()];
    failingDisk('private_assets', 'put');

    expect(fn () => app(FileService::class)->copy($root->fresh()))->toThrow(RuntimeException::class);

    expect([File::query()->count(), Storage::disk('assets')->allFiles(), Storage::disk('private_assets')->allFiles()])->toBe($before);
});

test('chunks never wait on the public disk, and a failed completion can be tried again', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', 6, 1, 'text/plain', $folder->id, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', 'secret'));
    expect($upload->disk)->toBe('assets')->and(Storage::disk('assets')->allFiles())->toBe([]);
    setAccess($folder, 'private');

    $working = Storage::disk('private_assets');
    failingDisk('private_assets', 'put');
    expect(fn () => $service->completeChunkUpload($upload->upload_id))->toThrow(RuntimeException::class);
    expect(File::query()->where('name', 'chunked.txt')->exists())->toBeFalse()
        ->and(Storage::disk('assets')->allFiles())->toBe([])
        ->and($service->getUploadStatus($upload->upload_id)['uploaded_chunks'])->toBe(1);

    Storage::set('private_assets', $working);
    $file = $service->completeChunkUpload($upload->upload_id);
    assertFileReadable($file, 'private_assets', 'secret');
    expect(Storage::disk('private_assets')->allFiles())->toBe([$file->storage_path])
        ->and(Storage::disk('assets')->allFiles())->toBe([]);
});

test('a chunked upload started by an older release can still be completed', function () {
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', 7, 1, 'text/plain', null, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', 'content'));
    $chunk = "chunks/{$upload->upload_id}/chunk_0";
    Storage::disk('private_assets')->delete($chunk);
    Storage::disk('assets')->put($chunk, 'content');

    $file = $service->completeChunkUpload($upload->upload_id);

    assertFileReadable($file, 'assets', 'content');
    expect(Storage::disk('assets')->allFiles())->toBe([$file->storage_path]);
});

test('when the private copy fails, the access does not change', function () {
    $folder = app(FileService::class)->createFolder('Folder');
    $first = uploadWithContent('first.txt', 'one', $folder->id);
    uploadWithContent('second.txt', 'two', $folder->id);
    failingDisk('private_assets', 'put');

    expect(fn () => setAccess($folder, 'private'))->toThrow(RuntimeException::class);
    expect($folder->fresh()->access)->toBeNull()->and($first->fresh()->isEffectivelyPrivate())->toBeFalse();
    assertFileReadable($first, 'assets', 'one');

    $vault = app(FileService::class)->createFolder('Vault');
    setAccess($vault, 'private');
    expect(fn () => app(FileService::class)->move($first->fresh(), $vault->id))->toThrow(RuntimeException::class);
    expect($first->fresh()->parent_id)->toBe($folder->id);
    assertFileReadable($first, 'assets', 'one');
});

test('a private file never touches the public disk, also when that disk is requested', function () {
    $file = uploadWithContent('secret.txt', 'secret');
    setAccess($file, 'private');
    failingDisk('assets', 'put');

    $moved = app(FileService::class)->move($file->fresh(), null, 'assets');

    assertFileReadable($moved, 'private_assets', 'secret');
});

test('public bytes that cannot be removed are remembered and removed later', function (string $change) {
    $file = uploadWithContent('secret.txt', 'secret');
    $working = Storage::disk('assets');
    failingDisk('assets', 'delete');

    $change === 'delete' ? app(FileService::class)->forceDelete($file) : setAccess($file, 'private');
    expect(obsoletePaths())->toBe([$file->storage_path]);
    $working->assertExists($file->storage_path);
    $this->artisan('externa:migrate-private-files-disk')->expectsOutputToContain('1 item(s) could not be moved or removed')->assertFailed();

    Storage::set('assets', $working);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect(obsoletePaths())->toBe([])->and($working->allFiles())->toBe([]);
})->with(['delete', 'make private']);

test('identical uploads have version rows of their own', function () {
    $staying = uploadWithContent('staying.txt', 'same content');
    $moving = uploadWithContent('moving.txt', 'same content');
    expect($moving->storage_path)->toBe($staying->storage_path)
        ->and($moving->current_version_id)->not->toBe($staying->current_version_id);

    setAccess($moving, 'private');

    foreach ([$staying, $moving] as $file) {
        $file->refresh();
        expect($file->currentVersion->only(['file_id', 'disk', 'storage_path']))->toBe(['file_id' => $file->id, 'disk' => $file->disk, 'storage_path' => $file->storage_path]);
    }
});

test('a version row shared by an older release is split', function (string $first, string $second) {
    $files = ['owner' => uploadWithContent('owner.txt', 'same content'), 'other' => uploadWithContent('other.txt', 'same content')];
    $files['other']->currentVersion()->sole()->delete();
    $files['other']->forceFill(['current_version_id' => $files['owner']->current_version_id])->save();

    setAccess($files[$first], 'private');
    assertFileReadable($files[$first], 'private_assets');
    assertFileReadable($files[$second], 'assets');
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();

    foreach ($files as $file) {
        $file->refresh();
        expect($file->currentVersion->only(['file_id', 'disk', 'storage_path']))->toBe(['file_id' => $file->id, 'disk' => $file->disk, 'storage_path' => $file->storage_path]);
    }
})->with([['owner', 'other'], ['other', 'owner']]);

test('earlier versions follow the privacy of their file and go with it', function () {
    $file = uploadWithContent('report.txt', 'first draft');
    $shared = uploadWithContent('public.txt', 'first draft');
    app(FileService::class)->replaceFile($file, UploadedFile::fake()->createWithContent('report.txt', 'final'));

    setAccess($file, 'private');
    expect($file->versions()->pluck('disk')->unique()->all())->toBe(['private_assets'])
        ->and(Storage::disk('private_assets')->allFiles())->toHaveCount(2);
    assertFileReadable($shared, 'assets', 'first draft');
    expect(Storage::disk('assets')->allFiles())->toBe([$shared->storage_path]);

    app(FileService::class)->forceDelete($file->fresh());
    expect(Storage::disk('private_assets')->allFiles())->toBe([]);
    assertFileReadable($shared, 'assets', 'first draft');
});

test('files in the trash follow their folder and come back private', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    $file = uploadWithContent('trashed.txt', 'secret', $folder->id);
    $file->delete();

    setAccess($folder, 'private');
    assertFileReadable($file, 'private_assets', 'secret');
    expect(Storage::disk('assets')->allFiles())->toBe([]);

    app(FileService::class)->restore($file->fresh());
    expect($file->fresh()->isEffectivelyPrivate())->toBeTrue();
});

test('the command repairs what an older release left on the public disk', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    $file = uploadWithContent('current.txt', 'old', $folder->id);
    app(FileService::class)->replaceFile($file, UploadedFile::fake()->createWithContent('current.txt', 'new'));
    $trashed = uploadWithContent('trashed.txt', 'trashed', $folder->id);
    $trashed->delete();
    DB::table('files')->where('id', $folder->id)->update(['access' => 'private', 'effective_access' => 'private']);
    expect(Storage::disk('assets')->allFiles())->toHaveCount(3);

    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();

    assertFileReadable($file, 'private_assets', 'new');
    assertFileReadable($trashed, 'private_assets', 'trashed');
    expect(Storage::disk('assets')->allFiles())->toBe([])
        ->and(Storage::disk('private_assets')->allFiles())->toHaveCount(3);
});

test('cached images never lie on the public disk, whatever the size, focal point or timing', function () {
    $image = app(FileService::class)->uploadFile(UploadedFile::fake()->image('photo.jpg', 400, 300), null, 'assets');
    $stale = $image->fresh();
    $image = app(FileService::class)->updateMetadata($image, ['focal_point_x' => 0.2, 'focal_point_y' => 0.8]);
    $transforms = app(FileTransformService::class);

    $paths = [$transforms->ensureThumbnail($image, 77), $transforms->ensureTransform($image, ['fit' => 'cover', 'width' => 90, 'height' => 40])];
    expect(Storage::disk('assets')->allFiles())->toBe([$image->storage_path]);
    Storage::disk('private_assets')->assertExists($paths);
    $this->seed(PermissionSeeder::class);
    $this->actingAs(grantFilePermissions(User::factory()->create(), [PermissionEnum::CanShowFiles->value]));
    $this->get(route('files.thumbnail', ['file' => $image, 'size' => 77]))->assertOk();

    // A warm-up that loaded the file before it became private.
    setAccess($image, 'private');
    rescue(fn () => $transforms->ensureThumbnail($stale, 55), report: false);
    expect(Storage::disk('assets')->allFiles())->toBe([]);
});

test('the command clears images cached on the public disk by older releases', function () {
    $file = uploadWithContent('public.txt', 'public');
    Storage::disk('assets')->put(dirname($file->storage_path).'/transforms/unknown-size-or-focal-point.webp', 'image');
    $working = Storage::disk('assets');

    failingDisk('assets', 'deleteDirectory');
    $this->artisan('externa:migrate-private-files-disk')->assertFailed();

    Storage::set('assets', $working);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect($working->allFiles())->toBe([$file->storage_path]);
});

test('the command takes unfinished uploads of older releases off the public disk', function () {
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', 7, 1, 'text/plain', null, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', 'content'));
    $chunk = "chunks/{$upload->upload_id}/chunk_0";
    Storage::disk('private_assets')->delete($chunk);
    Storage::disk('assets')->put($chunk, 'content');
    // Left by a clean-up that failed after its session was gone.
    Storage::disk('assets')->put('chunks/without-session/merged', 'orphan');

    $working = Storage::disk('private_assets');
    failingDisk('private_assets', 'put');
    $this->artisan('externa:migrate-private-files-disk')->assertFailed();
    Storage::disk('assets')->assertExists($chunk);

    Storage::set('private_assets', $working);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect(Storage::disk('assets')->allFiles())->toBe([]);
    assertFileReadable($service->completeChunkUpload($upload->upload_id), 'assets', 'content');
});

test('bytes of a rolled back upload that cannot be removed are remembered', function () {
    $working = Storage::disk('assets');
    failingDisk('assets', 'delete');

    expect(fn () => DB::transaction(function (): void {
        uploadWithContent('rolled-back.txt', 'content');

        throw new RuntimeException('Rolled back.');
    }))->toThrow(RuntimeException::class, 'Rolled back.');

    $path = $working->allFiles()[0];
    expect(File::query()->exists())->toBeFalse()->and(obsoletePaths())->toBe([$path]);
    Storage::set('assets', $working);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect($working->allFiles())->toBe([])->and(obsoletePaths())->toBe([]);
});

test('the command fails while unknown public objects are not reviewed, and leaves them', function (string $path) {
    Storage::disk('assets')->put($path, 'unknown');
    Storage::disk('assets')->put('.gitignore', '*');
    Log::spy();

    $this->artisan('externa:migrate-private-files-disk')->expectsOutputToContain('1 object(s) on the public disk belong to no file')->assertFailed();
    $this->artisan('externa:migrate-private-files-disk', ['--unknown-reviewed' => true])->assertSuccessful();

    Storage::disk('assets')->assertExists($path);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['paths'] ?? []) === [$path]);
})->with(['2026/11/unknown.txt', '2026/11/.hidden_65f.txt']);

test('a private folder counts at any depth, for the bytes and for the stored access', function () {
    $root = app(FileService::class)->createFolder('Root');
    $parentId = $root->id;
    foreach (range(1, 70) as $level) { // short names: the path column holds 255 characters
        $parentId = app(FileService::class)->createFolder('f', $parentId)->id;
    }
    setAccess($root, 'private');

    $file = uploadWithContent('deep.txt', 'deep secret', $parentId);

    expect($file->fresh()->effective_access)->toBe('private');
    assertFileReadable($file, 'private_assets', 'deep secret');
});

test('folders that lead back to themselves count as private', function () {
    $first = app(FileService::class)->createFolder('First');
    $second = app(FileService::class)->createFolder('Second', $first->id);
    DB::table('files')->where('id', $first->id)->update(['parent_id' => $second->id]);

    $file = uploadWithContent('loop.txt', 'secret', $second->id);

    expect($file->fresh()->effective_access)->toBe('private')->and($file->disk)->toBe('private_assets');
    app(FileEffectiveAccessService::class)->backfillAll();
    expect($second->fresh()->effective_access)->toBe('private');
});

test('the command never publishes a file', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    setAccess($folder, 'private');
    $file = uploadWithContent('secret.txt', 'secret', $folder->id);
    DB::table('files')->where('id', $folder->id)->update(['access' => null]);

    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();

    assertFileReadable($file, 'private_assets', 'secret');
    expect($file->fresh()->effective_access)->toBe('private')
        ->and(Storage::disk('assets')->allFiles())->toBe([]);
});

test('a copy uses the current row, not the one the caller loaded earlier', function () {
    $folder = app(FileService::class)->createFolder('Vault');
    setAccess($folder, 'private');
    $file = uploadWithContent('report.txt', 'old');
    $stale = $file->fresh();
    app(FileService::class)->replaceFile($file, UploadedFile::fake()->createWithContent('report.txt', 'new'));
    app(FileService::class)->move($file->fresh(), $folder->id);

    $copy = app(FileService::class)->copy($stale);

    expect($copy->parent_id)->toBe($folder->id);
    assertFileReadable($copy, 'private_assets', 'new');

    // Deleting through the old row gives up the bytes the file really has.
    app(FileService::class)->forceDelete($copy);
    app(FileService::class)->forceDelete($stale);
    expect([...Storage::disk('assets')->allFiles(), ...Storage::disk('private_assets')->allFiles()])->toBe([]);
});

test('a file without its bytes cannot be copied', function () {
    $file = uploadWithContent('broken.txt', 'content');
    Storage::disk('assets')->delete($file->storage_path);

    expect(fn () => app(FileService::class)->copy($file))->toThrow(RuntimeException::class, "({$file->id}) cannot be copied: its bytes are missing");
    expect(File::query()->count())->toBe(1);
});

test('the rest of a failed write is never reused for a later upload', function () {
    $working = Storage::disk('assets');
    $failing = Mockery::mock($working)->makePartial();
    $failing->shouldReceive('put')->andReturnUsing(function (string $path) use ($working): bool {
        $working->put($path, 'same con');

        return false;
    });
    $failing->shouldReceive('delete')->andReturn(false);
    Storage::set('assets', $failing);
    expect(fn () => uploadWithContent('first.txt', 'same content'))->toThrow(RuntimeException::class);
    $partial = $working->allFiles()[0];
    expect(FileVersion::query()->where('storage_path', $partial)->sole()->hash)->toBe(hash('sha256', 'same content'));

    Storage::set('assets', $working);
    $file = uploadWithContent('second.txt', 'same content');

    expect($file->storage_path)->not->toBe($partial);
    assertFileReadable($file, 'assets');
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect($working->allFiles())->toBe([$file->storage_path]);
});

test('moving unfinished uploads never loses or replaces a good part', function () {
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', 6, 2, 'text/plain', null, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', 'one'));
    $service->uploadChunk($upload->upload_id, 1, UploadedFile::fake()->createWithContent('chunk', 'two'));
    [$first, $second] = ["chunks/{$upload->upload_id}/chunk_0", "chunks/{$upload->upload_id}/chunk_1"];
    // The first part was sent again after the upgrade, the second is still where the old release put it.
    Storage::disk('assets')->put($first, 'old');
    Storage::disk('assets')->put($second, 'two');
    Storage::disk('private_assets')->delete($second);
    $public = Storage::disk('assets');
    $private = Storage::disk('private_assets');

    // Unreadable source.
    $unreadable = Mockery::mock($public)->makePartial();
    $unreadable->shouldReceive('get')->andReturn(null);
    Storage::set('assets', $unreadable);
    $this->artisan('externa:migrate-private-files-disk')->assertFailed();
    expect($public->get($second))->toBe('two')->and($private->allFiles())->toBe([$first]);

    // A write that stops half-way.
    Storage::set('assets', $public);
    $halfWritten = Mockery::mock($private)->makePartial();
    $halfWritten->shouldReceive('put')->andReturnUsing(function (string $path) use ($private): bool {
        $private->put($path, 't');

        return false;
    });
    Storage::set('private_assets', $halfWritten);
    $this->artisan('externa:migrate-private-files-disk')->assertFailed();
    expect($public->get($second))->toBe('two');

    Storage::set('private_assets', $private);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect($public->allFiles())->toBe([]);
    assertFileReadable($service->completeChunkUpload($upload->upload_id), 'assets', 'onetwo');
});

test('sending a part again never damages the good one', function (string $operation, bool $canDelete) {
    $service = app(FileService::class);
    $upload = $service->initChunkUpload('chunked.txt', 6, 2, 'text/plain', null, 'assets');
    $service->uploadChunk($upload->upload_id, 0, UploadedFile::fake()->createWithContent('chunk', 'one'));
    $part = "chunks/{$upload->upload_id}/chunk_0";
    $working = Storage::disk('private_assets');
    $failing = Mockery::mock($working)->makePartial();
    $failing->shouldReceive($operation)->andReturnUsing(function (string $path) use ($working, $operation): bool {
        if ($operation === 'put') {
            $working->put($path, 'o');
        }

        return false;
    });
    if (! $canDelete) {
        $failing->shouldReceive('delete')->andReturn(false);
    }
    Storage::set('private_assets', $failing);

    foreach ([0, 1] as $index) {
        expect(fn () => $service->uploadChunk($upload->upload_id, $index, UploadedFile::fake()->createWithContent('chunk', 'two')))->toThrow(RuntimeException::class);
    }
    expect($working->get($part))->toBe('one')
        ->and($working->exists("chunks/{$upload->upload_id}/chunk_1"))->toBeFalse()
        ->and($service->getUploadStatus($upload->upload_id)['uploaded_chunk_indices'])->toBe([0]);

    // The good copy of an older release is still taken, not the rest of the failed write.
    Storage::disk('assets')->put("chunks/{$upload->upload_id}/chunk_1", 'two');
    Storage::set('private_assets', $working);
    $this->artisan('externa:migrate-private-files-disk')->assertSuccessful();
    expect($working->get("chunks/{$upload->upload_id}/chunk_1"))->toBe('two');

    // Sending a part again replaces it, and nothing is left behind.
    $service->uploadChunk($upload->upload_id, 1, UploadedFile::fake()->createWithContent('chunk', 'six'));
    $file = $service->completeChunkUpload($upload->upload_id);
    assertFileReadable($file, 'assets', 'onesix');
    expect($working->allFiles())->toBe([]);
})->with([['put', true], ['put', false], ['move', true]]);
