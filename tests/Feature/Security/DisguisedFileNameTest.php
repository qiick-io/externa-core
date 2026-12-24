<?php

declare(strict_types=1);

use App\Enums\FileAccessEnum;
use App\Enums\PermissionEnum;
use App\Models\Chat;
use App\Models\User;
use App\Services\Chat\ChatAttachmentUploadService;
use App\Services\Files\SafeFileNameService;
use App\Services\FileService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * Invisible characters can make a file name read as another one, such as a different extension
 * (GHSA-qhjc-3x6q-p2x8).
 */

const DISGUISED_NAME = "report\u{202E}gnp.txt";

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    Storage::fake('assets');
    Storage::fake('private_assets');
    $this->user = grantFilePermissions(User::factory()->create(), array_map(fn (PermissionEnum $permission): string => $permission->value, [
        PermissionEnum::CanShowFiles, PermissionEnum::CanCreateFiles, PermissionEnum::CanEditFiles,
        PermissionEnum::CanUpdateFileMetadata, PermissionEnum::CanDownloadFiles,
    ]));
    $this->actingAs($this->user);
});

it('refuses a disguised name on upload, rename, folders and download names', function (string $name): void {
    $file = makeStoredFile('plain.txt');

    $this->postJson(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent($name, 'text')])->assertUnprocessable();
    $this->postJson(route('files.folders.store'), ['name' => $name])->assertUnprocessable();
    $this->patchJson(route('files.rename', $file), ['name' => $name])->assertUnprocessable();
    $this->patchJson(route('files.update', $file), ['download_name' => $name])->assertJsonValidationErrors('download_name');
    $this->postJson(route('files.uploads.init'), ['file_name' => $name, 'total_size' => 4, 'total_chunks' => 1])->assertUnprocessable();

    expect($file->fresh()->only('name', 'download_name'))->toBe(['name' => 'plain.txt', 'download_name' => null]);
})->with([DISGUISED_NAME, "in\u{200B}visible.txt", "a\u{2066}b\u{2069}.txt", "bom\u{FEFF}.txt"]);

it('accepts names with joiners, which emoji and some scripts need', function (string $name): void {
    $this->postJson(route('files.upload'), ['file' => UploadedFile::fake()->createWithContent($name, 'text')])->assertSuccessful()->assertJsonPath('name', $name);
})->with(["family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}.txt", "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}.txt"]);

it('keeps a file usable that an earlier release stored with a disguised name', function (): void {
    $file = makeStoredFile('plain.txt');
    $file->forceFill(['name' => DISGUISED_NAME])->save();

    app(FileService::class)->updateMetadata($file->fresh(), ['access' => FileAccessEnum::Private->value]);
    $copy = app(FileService::class)->copy($file->fresh());

    expect($copy->storage_path)->not->toContain("\u{202E}")
        ->and($file->fresh()->downloadFilename())->toBe('report_gnp.txt')
        ->and(SafeFileNameService::archiveSegment(DISGUISED_NAME))->toBe('report_gnp.txt');
    $this->get(route('files.download', $file))->assertOk();
});

it('refuses a disguised name on chat attachments', function (): void {
    Storage::fake('local');
    $chat = Chat::factory()->create(['created_by_user_id' => $this->user->id]);
    $service = app(ChatAttachmentUploadService::class);

    expect(fn () => $service->storeSingle($this->user, UploadedFile::fake()->createWithContent(DISGUISED_NAME, 'text')))->toThrow(ValidationException::class)
        ->and(fn () => $service->init($this->user, DISGUISED_NAME, 4, 1))->toThrow(ValidationException::class);
});
