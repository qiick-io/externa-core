<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    Storage::fake('assets');
    $this->actingAs(grantFilePermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
        PermissionEnum::CanEditFiles->value,
    ]));
});

it('rejects completing an upload when its byte count differs from the declared size', function (): void {
    $upload = $this->postJson(route('files.uploads.init'), [
        'file_name' => 'report.txt',
        'total_size' => 3,
        'total_chunks' => 1,
    ])->assertSuccessful()->json('upload_id');

    $this->post(route('files.uploads.chunk'), [
        'upload_id' => $upload,
        'chunk_index' => 0,
        'chunk' => UploadedFile::fake()->createWithContent('part.txt', 'text'),
    ])->assertSuccessful();

    $this->postJson(route('files.uploads.complete'), ['upload_id' => $upload])->assertUnprocessable();
    $this->assertDatabaseMissing('files', ['name' => 'report.txt']);
});

it('returns not found for the retired generic file attachment route', function (): void {
    $file = File::factory()->create();

    $this->postJson('/files/'.$file->getRouteKey().'/attach')->assertNotFound();
});

it('aborts a remote import when the transport reports that the byte limit was reached', function (): void {
    Http::fake(function ($request, array $options) {
        ($options['progress'] ?? static fn () => null)(0, 25 * 1024 * 1024 + 1, 0, 0);

        return Http::response('Report', 200, ['Content-Type' => 'text/plain']);
    });

    $this->postJson(route('files.import-url'), ['url' => 'https://example.com/report.txt'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');
    $this->assertDatabaseMissing('files', ['name' => 'report.txt']);
});
