<?php

declare(strict_types=1);

use App\Enums\FileAccessEnum;
use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorageService;
use App\Services\FileService;
use App\Services\Uploads\SafeUploadMimeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * The extension that is checked is the one that is stored: no invisible character may hide a blocked one
 * (GHSA-qhjc-3x6q-p2x8).
 */

dataset('invisible characters', [
    'zero width space' => "\u{200B}", 'zero width non-joiner' => "\u{200C}", 'zero width joiner' => "\u{200D}",
    'word joiner' => "\u{2060}", 'byte order mark' => "\u{FEFF}", 'soft hyphen' => "\u{00AD}",
    'right-to-left override' => "\u{202E}", 'left-to-right isolate' => "\u{2066}", 'left-to-right mark' => "\u{200E}",
    'line separator' => "\u{2028}", 'grapheme joiner' => "\u{034F}", 'hangul filler' => "\u{3164}",
    'variation selector' => "\u{FE0F}", 'variation selector supplement' => "\u{E0100}", 'mongolian variation selector' => "\u{180B}",
    'tag character' => "\u{E0061}", 'private use' => "\u{E000}", 'unassigned' => "\u{0378}",
]);

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    Storage::fake('assets');
    Storage::fake('private_assets');
    $this->actingAs(grantFilePermissions(User::factory()->create(), array_map(fn (PermissionEnum $permission): string => $permission->value, [
        PermissionEnum::CanShowFiles, PermissionEnum::CanCreateFiles, PermissionEnum::CanEditFiles, PermissionEnum::CanCopyFiles,
    ])));
});

it('refuses a blocked extension with an invisible character', function (string $character): void {
    $file = makeStoredFile('plain.txt');
    $text = str_repeat('plain words ', 500);

    foreach (['php', 'js', 'html', 'svg', 'phtml'] as $extension) {
        foreach (["evil.{$extension}{$character}", "evil.{$character}{$extension}", 'evil.'.$extension[0].$character.substr($extension, 1)] as $name) {
            expect(SafeUploadMimeService::extensionOf($name))->toBe($extension);
            $this->postJson(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent($name, $text)])->assertUnprocessable();
            $this->postJson(route('files.uploads.init'), ['file_name' => $name, 'total_size' => 4, 'total_chunks' => 1])->assertUnprocessable();
            $this->patchJson(route('files.rename', $file), ['name' => $name])->assertUnprocessable();
        }
    }

    expect(File::query()->count())->toBe(1);
})->with('invisible characters');

it('never builds a storage path with a blocked extension', function (string $character): void {
    foreach (['php', 'js', 'html', 'svg'] as $extension) {
        $path = app(FileStorageService::class)->generateStoragePath("evil.{$extension}{$character}", 'assets');

        expect($path)->toEndWith('.bin')->toMatch('/^[\x21-\x7E]+$/');
    }
})->with('invisible characters');

it('neutralises a name that an earlier release accepted when the file moves or is copied', function (): void {
    $file = makeStoredFile('plain.txt');
    $file->forceFill(['name' => "evil.php\u{200D}"])->save();

    $copy = app(FileService::class)->copy($file->fresh());
    app(FileService::class)->updateMetadata($file->fresh(), ['access' => FileAccessEnum::Private->value]);

    expect($copy->storage_path)->toEndWith('.bin')->and($file->fresh()->storage_path)->toEndWith('.bin');
});

it('keeps the extension of ordinary and emoji names', function (string $name, string $extension): void {
    $this->postJson(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent($name, 'text')])->assertSuccessful();

    expect(File::query()->sole()->storage_path)->toEndWith('.'.$extension);
})->with([['Report 2026.txt', 'txt'], ["I \u{2764}\u{FE0F} you.txt", 'txt'], ["\u{1F468}\u{200D}\u{1F467}.TXT", 'TXT'], ['archive.tar.txt', 'txt']]);
