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
