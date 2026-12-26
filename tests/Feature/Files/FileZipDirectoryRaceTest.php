<?php

declare(strict_types=1);

use App\Services\Files\FileZipService;
use Illuminate\Filesystem\Filesystem as BaseFilesystem;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->zipRoot = storage_path('framework/testing/zip-race-'.Str::uuid());
    Filesystem::ensureDirectoryExists(dirname($this->zipRoot));
});

afterEach(function (): void {
    Filesystem::deleteDirectory($this->zipRoot);
});

test('a zip is built when another export creates the directory at the same moment', function (): void {
    // Acts as the other export between the service's check and its real mkdir(), which then fails.
    $filesystem = new class extends BaseFilesystem
    {
        public int $failedAttempts = 0;

        public function makeDirectory($path, $mode = 0755, $recursive = false, $force = false): bool
        {
            \mkdir($path, 0755, true);

            try {
                return parent::makeDirectory($path, $mode, $recursive, $force);
            } catch (ErrorException $exception) {
                $this->failedAttempts++;

                throw $exception;
            }
        }
    };
    Filesystem::swap($filesystem);

    $path = app(FileZipService::class)->buildZipArchive([], $this->zipRoot.'/1/export.zip');

    // One failed attempt proves that the race really ran.
    expect($filesystem->failedAttempts)->toBe(1)
        ->and($path)->toBe($this->zipRoot.'/1/export.zip')
        ->and(is_dir(dirname($path)))->toBeTrue();
});

test('a directory that cannot be created still fails', function (): void {
    // A file in the place of the parent directory.
    Filesystem::put($this->zipRoot, '');

    try {
        expect(fn () => app(FileZipService::class)->buildZipArchive([], $this->zipRoot.'/1/export.zip'))
            ->toThrow(ErrorException::class, 'mkdir()');
    } finally {
        Filesystem::delete($this->zipRoot);
    }
});
