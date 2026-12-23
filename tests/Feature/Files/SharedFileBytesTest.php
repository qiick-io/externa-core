<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\User;
use App\Services\FileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['files.default_disk' => 'assets']);
    Storage::fake('assets');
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
