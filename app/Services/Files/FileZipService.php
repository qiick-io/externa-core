<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipStream\ZipStream;

/**
 * Zip downloads of file-manager selections: where async zips live, how they are built under the
 * size cap, and their expiry cleanup.
 */
class FileZipService
{
    /** One try for each folder below `storage/app` that another export can create first, and a last one. */
    private const int DIRECTORY_ATTEMPTS = 3;

    /**
     * Absolute path where a user's async zip job should be written.
     */
    public function zipStoragePath(int $userId, string $jobId): string
    {
        return storage_path('app/zips/'.$userId.'/'.$jobId.'.zip');
    }

    /**
     * Build a zip of the given files/folders. Returns absolute path.
     *
     * @param  list<int>  $fileIds
     *
     * @throws \RuntimeException When the archive cannot be created or exceeds max size
     */
    public function buildZipArchive(array $fileIds, ?string $destinationPath = null, ?int $maxBytes = null): string
    {
        $files = File::query()->whereIntegerInRaw('id', $fileIds)->lazyById();
        $zipPath = $destinationPath ?? storage_path('app/tmp/files-'.Str::uuid().'.zip');
        $maxBytes ??= (int) config('files.zip_max_bytes', 104_857_600);

        // makeDirectory() fails when another export creates the folder or its parent first.
        $directory = dirname($zipPath);
        retry(self::DIRECTORY_ATTEMPTS, static fn (): bool => Filesystem::isDirectory($directory) || Filesystem::makeDirectory($directory, 0755, true));

        $stagingPath = tempnam($directory, '.externa-zip-');
        $output = $stagingPath === false ? false : fopen($stagingPath, 'wb');
        if ($output === false) {
            if ($stagingPath !== false) {
                Filesystem::delete($stagingPath);
            }

            throw new \RuntimeException('Unable to create zip archive.');
        }

        try {
            $zip = new ZipStream(outputStream: $output, sendHttpHeaders: false);
            $totalBytes = 0;
            /** @var array<string, true> $usedNames */
            $usedNames = [];

            foreach ($files as $file) {
                $totalBytes = $this->addFileToZip($zip, $file, $this->uniqueEntryName($usedNames, '', $file->name), $totalBytes, $maxBytes, $usedNames);
            }

            $zip->finish();
            if (! fflush($output) || ! Filesystem::move($stagingPath, $zipPath)) {
                throw new \RuntimeException('Unable to save zip archive.');
            }
        } finally {
            fclose($output);
            if (is_file($stagingPath)) {
                Filesystem::delete($stagingPath);
            }
        }

        return $zipPath;
    }

    /**
     * Delete zip files older than the configured TTL. Returns count removed, or found on a dry run.
     */
    public function cleanupExpiredZips(bool $isDryRun = false): int
    {
        $ttlMinutes = (int) config('files.zip_ttl_minutes', 60);
        $cutoff = now()->subMinutes($ttlMinutes)->getTimestamp();
        $root = storage_path('app/zips');

        if (! is_dir($root)) {
            return 0;
        }

        $cleanedCount = 0;

        foreach (glob($root.'/*/*.zip') ?: [] as $zipPath) {
            $modifiedAt = @filemtime($zipPath);

            if ($modifiedAt === false || $modifiedAt > $cutoff) {
                continue;
            }

            if ($isDryRun || @unlink($zipPath)) {
                $cleanedCount++;
            }
        }

        return $cleanedCount;
    }

    /**
     * Add a file (or a folder recursively) and return the running byte total.
     *
     * @param  array<string, true>  $usedNames  Entry names so far, folded for comparison
     *
     * @throws \RuntimeException When the running total would exceed `$maxBytes`
     */
    private function addFileToZip(ZipStream $zip, File $file, string $entryName, int $totalBytes, int $maxBytes, array &$usedNames): int
    {
        if ($file->isFolder()) {
            $zip->addDirectory($entryName);

            foreach ($file->children()->lazyById() as $child) {
                $totalBytes = $this->addFileToZip(
                    $zip,
                    $child,
                    $this->uniqueEntryName($usedNames, $entryName.'/', $child->name),
                    $totalBytes,
                    $maxBytes,
                    $usedNames,
                );
            }

            return $totalBytes;
        }

        if (! $file->storage_path || ! Storage::disk($file->disk)->exists($file->storage_path)) {
            return $totalBytes;
        }

        $size = (int) ($file->size ?? 0);
        if ($totalBytes + $size > $maxBytes) {
            throw new \RuntimeException('Zip exceeds the maximum allowed size.');
        }

        $source = Storage::disk($file->disk)->readStream($file->storage_path);
        if (! is_resource($source)) {
            return $totalBytes;
        }

        // A remote source need not be seekable or report its byte length. Count the bytes as
        // they land in a temporary file before adding the entry to the streaming archive.
        $entry = tmpfile();
        try {
            if ($entry === false) {
                throw new \RuntimeException('Unable to stage zip entry.');
            }

            $bytes = stream_copy_to_stream($source, $entry, $maxBytes - $totalBytes + 1);
            if ($bytes === false || $totalBytes + $bytes > $maxBytes) {
                throw new \RuntimeException('Zip exceeds the maximum allowed size.');
            }

            rewind($entry);
            // ZipStream finishes deflate at EOF. Passing exactSize can stop the read before EOF.
            $zip->addFileFromStream($entryName, $entry);

            return $totalBytes + $bytes;
        } finally {
            fclose($source);
            if (is_resource($entry)) {
                fclose($entry);
            }
        }
    }

    /**
     * A second entry of the same name would replace the first, so it gets a number: `report (2).txt`.
     * Names that differ only in case or Unicode form are the same file on Windows and macOS.
     *
     * @param  array<string, true>  $usedNames
     */
    private function uniqueEntryName(array &$usedNames, string $parent, string $name): string
    {
        $segment = SafeFileNameService::archiveSegment($name);
        $extension = pathinfo($segment, PATHINFO_EXTENSION);
        $extension = $extension === '' || $segment === '.'.$extension ? '' : '.'.$extension;
        $base = $extension === '' ? $segment : substr($segment, 0, -strlen($extension));
        $candidate = $segment;

        for ($number = 2; isset($usedNames[$this->foldedName($parent.$candidate)]); $number++) {
            $candidate = "{$base} ({$number}){$extension}";
        }

        $usedNames[$this->foldedName($parent.$candidate)] = true;

        return $parent.$candidate;
    }

    private function foldedName(string $name): string
    {
        return mb_strtolower(Str::isAscii($name) ? $name : (\Normalizer::normalize($name) ?: $name));
    }
}
