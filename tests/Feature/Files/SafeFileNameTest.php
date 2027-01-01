<?php

declare(strict_types=1);

use App\Ai\Tools\ManageFiles;
use App\Enums\FileTypeEnum;
use App\Enums\RoleEnum;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileZipService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request as ToolRequest;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->user = User::factory()->create();
    $this->user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($this->user);
});

dataset('unsafe names', [
    'parent path' => ['../../../../tmp/zipslip.txt'],
    'absolute path' => ['/etc/passwd.txt'],
    'windows path' => ['..\\..\\evil.txt'],
    'control character' => ["report\n.txt"],
    'parent folder' => ['..'],
    'current folder' => ['.'],
]);

it('refuses a name that is more than one path segment', function (string $name): void {
    $file = File::factory()->create(['name' => 'report.txt']);

    $this->patchJson("/files/{$file->id}/rename", ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson(route('files.folders.store'), ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson(route('files.uploads.init'), ['file_name' => $name, 'total_size' => 1, 'total_chunks' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('file_name');
    expect((string) (new ManageFiles)->handle(new ToolRequest(['action' => 'create_folder', 'name' => $name])))->toStartWith('Error:')
        ->and($file->fresh()->name)->toBe('report.txt')
        ->and(File::query()->count())->toBe(1);
})->with('unsafe names');

it('keeps ordinary names with dots, spaces and Unicode', function (): void {
    $file = File::factory()->create(['name' => 'report.txt']);

    foreach (['a..b.txt', '.hidden', 'Übersicht 2026 – v1.2.txt', 'レポート.txt'] as $name) {
        $this->patch("/files/{$file->id}/rename", ['name' => $name])->assertSessionHasNoErrors();
        expect($file->fresh()->name)->toBe($name);
    }
});

it('writes names stored by earlier releases as one ZIP path segment', function (): void {
    Storage::fake('local');
    $folder = File::factory()->create(['name' => '../../evil', 'type' => FileTypeEnum::Folder, 'storage_path' => null]);
    foreach (['../../../tmp/zipslip.txt', '..\\nested.txt', '..'] as $index => $name) {
        Storage::disk('local')->put("stored/{$index}", 'content');
        File::factory()->create(['parent_id' => $folder->id, 'name' => $name, 'disk' => 'local', 'storage_path' => "stored/{$index}", 'size' => 7]);
    }

    $path = app(FileZipService::class)->buildZipArchive([$folder->id], tempnam(sys_get_temp_dir(), 'zip'));
    $zip = new ZipArchive;
    $zip->open($path);
    $entries = array_map(fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();
    unlink($path);

    expect($entries)->toHaveCount(4)->toContain('.._.._evil/', '.._.._evil/.._.._.._tmp_zipslip.txt', '.._.._evil/.._nested.txt', '.._.._evil/_');
});

it('keeps every ZIP entry portable and unique', function (): void {
    Storage::fake('local');
    $folder = File::factory()->create(['name' => 'C:\\evil', 'type' => FileTypeEnum::Folder, 'storage_path' => null]);
    $names = ['report.txt', 'Report.TXT', 'a/b.txt', 'a:b.txt', 'C:evil.txt', 'note.txt:stream', 'NUL.txt', 'dots...', 'Übersicht.txt', "U\u{0308}bersicht.txt", '.env', '.env'];
    foreach ($names as $index => $name) {
        Storage::disk('local')->put("stored/{$index}", "content {$index}");
        File::factory()->create(['parent_id' => $folder->id, 'name' => $name, 'disk' => 'local', 'storage_path' => "stored/{$index}", 'size' => 9]);
    }

    $path = app(FileZipService::class)->buildZipArchive([$folder->id], tempnam(sys_get_temp_dir(), 'zip'));
    $zip = new ZipArchive;
    $zip->open($path);
    $entries = [];
    for ($index = 1; $index < $zip->numFiles; $index++) {
        $entries[(string) $zip->getFromIndex($index)] = str_replace('C__evil/', '', (string) $zip->getNameIndex($index));
    }
    $zip->close();
    unlink($path);
    // Which of two equal names gets the number depends on how the database sorts them.
    expect(array_map(fn (string $entry): string => mb_strtolower((string) Normalizer::normalize($entry)), array_values($entries)))->toEqualCanonicalizing([
        'report.txt', 'report (2).txt', 'a_b.txt', 'a_b (2).txt', 'c_evil.txt', 'note.txt_stream', '_nul.txt', 'dots',
        'übersicht.txt', 'übersicht (2).txt', '.env', '.env (2)',
    ])->and($entries)->toHaveCount(count($names));
});

it('round-trips every streamed ZIP entry including empty files and binary data', function (): void {
    $disk = Storage::fake('local');
    $files = [
        'empty.txt' => '',
        'hello.txt' => "Hello\n",
        'binary.bin' => str_repeat("\0\x01\xff\x5a", 16_384),
    ];
    $ids = [];

    foreach ($files as $name => $contents) {
        $disk->put($name, $contents);
        $ids[] = File::factory()->create([
            'name' => $name,
            'disk' => 'local',
            'storage_path' => $name,
            'size' => strlen($contents),
        ])->id;
    }

    $path = app(FileZipService::class)->buildZipArchive($ids);
    $zip = new ZipArchive;
    $opened = $zip->open($path, ZipArchive::CHECKCONS);

    try {
        expect($opened)->toBeTrue();
        expect($zip->numFiles)->toBe(count($files));

        foreach ($files as $name => $contents) {
            expect($zip->getFromName($name))->toBe($contents);
        }
    } finally {
        if ($opened === true) {
            $zip->close();
        }
        unlink($path);
    }
});
