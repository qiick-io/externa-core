<?php

declare(strict_types=1);

use App\Enums\FilePermissionActionEnum;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\User;
use App\Services\FileService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    Storage::fake('assets');
    $user = User::factory()->create();
    grantFilePermissions($user, [
        PermissionEnum::CanShowFiles->value, PermissionEnum::CanEditFiles->value, PermissionEnum::CanDeleteFiles->value, PermissionEnum::CanDownloadFiles->value, PermissionEnum::CanUpdateFileMetadata->value,
    ]);
    $this->actingAs($user);
});

/** A folder with two subfolders that hold two files each: models loaded together refuse lazy loading. */
function nestedFolder(): File
{
    $root = File::query()->create(['type' => FileTypeEnum::Folder, 'name' => 'docs', 'path' => '/docs']);

    foreach (['one', 'two'] as $folderName) {
        $folder = File::query()->create(['type' => FileTypeEnum::Folder, 'name' => $folderName, 'path' => "/docs/{$folderName}", 'parent_id' => $root->id]);
        foreach (['a.txt', 'b.txt'] as $name) {
            makeStoredFile($name)->forceFill(['parent_id' => $folder->id])->save();
        }
    }

    return $root;
}

it('moves a nested folder to the trash and back', function (): void {
    $root = nestedFolder();

    $this->deleteJson(route('files.destroy', $root))->assertSuccessful();
    expect(File::query()->count())->toBe(0);

    app(FileService::class)->restore($root->fresh() ?? File::query()->withTrashed()->findOrFail($root->id));
    expect(File::query()->count())->toBe(7);
});

it('deletes several files at once', function (): void {
    $ids = [makeStoredFile('a.txt')->id, makeStoredFile('b.txt')->id, nestedFolder()->id];

    $this->postJson(route('files.bulk'), ['action' => 'delete', 'ids' => $ids])->assertSuccessful();

    expect(File::query()->count())->toBe(0);
});

it('renames a nested folder', function (): void {
    app(FileService::class)->rename(nestedFolder(), 'papers');

    expect(File::query()->where('path', 'like', '/docs%')->count())->toBe(0);
});

it('puts a nested folder into a ZIP archive', function (): void {
    $path = app(FileService::class)->buildZipArchive([nestedFolder()->id]);
    $archive = new ZipArchive;
    $archive->open($path);
    $names = array_map($archive->getNameIndex(...), range(0, $archive->numFiles - 1));
    $archive->close();
    unlink($path);

    expect($names)->toContain('docs/one/a.txt', 'docs/one/b.txt', 'docs/two/a.txt', 'docs/two/b.txt');
});

it('refuses a download name that is not one path segment', function (string $downloadName): void {
    $file = makeStoredFile('plain.jpg');

    $this->patchJson(route('files.update', $file), ['download_name' => $downloadName])->assertJsonValidationErrors('download_name');
    $this->patchJson(route('files.update', $file), ['download_name' => 'Annual report.jpg'])->assertSuccessful();

    expect($file->fresh()->download_name)->toBe('Annual report.jpg');
})->with(['../../etc/passwd', 'a\\b.jpg', '..']);

it('refuses such a download name through the API before it renames the file', function (): void {
    $this->seed(RoleSeeder::class);
    grantPublicFileActions([FilePermissionActionEnum::Read, FilePermissionActionEnum::Update]);
    $file = makeStoredFile('plain.jpg');
    auth()->logout();

    $this->patchJson("/api/v1/files/{$file->id}", ['name' => 'renamed.jpg', 'download_name' => 'a/b.jpg'])->assertJsonValidationErrors('download_name');

    expect($file->fresh()->name)->toBe('plain.jpg');
});

it('downloads a file that was stored with a slash in its download name', function (): void {
    $file = makeStoredFile('plain.jpg');
    $file->forceFill(['download_name' => '../../etc/passwd'])->save();

    $this->get(route('files.download', $file))->assertOk()->assertDownload('.._.._etc_passwd');
});
