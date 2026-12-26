<?php

declare(strict_types=1);

namespace App\Services\Files {
    /** Lets a test act as the other export between the service's check and its mkdir(). */
    final class FileZipDirectoryRaceFixture
    {
        public static ?\Closure $beforeMkdir = null;
    }

    function mkdir(string $directory, int $permissions = 0777, bool $recursive = false): bool
    {
        if (FileZipDirectoryRaceFixture::$beforeMkdir !== null) {
            (FileZipDirectoryRaceFixture::$beforeMkdir)($directory);
        }

        return \mkdir($directory, $permissions, $recursive);
    }
}

namespace {
    use App\Services\Files\FileZipDirectoryRaceFixture;
    use App\Services\Files\FileZipService;
    use Illuminate\Support\Facades\File as Filesystem;
    use Illuminate\Support\Str;

    beforeEach(function (): void {
        $this->zipRoot = storage_path('framework/testing/zip-race-'.Str::uuid());
        Filesystem::ensureDirectoryExists(dirname($this->zipRoot));
    });

    afterEach(function (): void {
        FileZipDirectoryRaceFixture::$beforeMkdir = null;
        Filesystem::deleteDirectory($this->zipRoot);
    });

    test('a zip is built when another export creates the directory at the same moment', function (): void {
        FileZipDirectoryRaceFixture::$beforeMkdir = function (string $directory): void {
            FileZipDirectoryRaceFixture::$beforeMkdir = null;
            \mkdir($directory, 0755, true);
        };

        $path = app(FileZipService::class)->buildZipArchive([], $this->zipRoot.'/1/export.zip');

        // Null proves that the service called the mkdir() above, so the race really ran.
        expect(FileZipDirectoryRaceFixture::$beforeMkdir)->toBeNull()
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
}
