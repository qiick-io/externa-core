<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\File;
use App\Models\FileUpload;
use App\Services\Files\FilePrivacyDiskService;
use App\Services\Files\FilesDiskService;
use App\Services\Files\FileStorageService;
use App\Services\Files\FileUploadService;
use App\Services\Files\SafeFileNameService;
use App\Services\Security\PlainTextSanitizerService;
use App\Services\Settings\Project\ProjectFilesSettingsService;
use App\Services\Uploads\ForbiddenUploadExtensionService;
use App\Services\Uploads\MimeTypeValidatorService;
use App\Services\Uploads\SafeUploadMimeService;
use App\Services\Uploads\UploadSizeLimiterService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Chunked file upload lifecycle (init / chunk / complete / status / stale cleanup).
 */
class FileChunkUploadService
{
    public const int MAX_CHUNKS = 10000;

    public function __construct(
        private readonly FileUploadService $uploads,
        private readonly FilePrivacyDiskService $privacyDisks,
        private readonly FileStorageService $storage,
        private readonly ProjectFilesSettingsService $filesSettings,
    ) {}

    /**
     * Begin a chunked upload session and return tracking metadata.
     */
    public function initChunkUpload(string $fileName, int $totalSize, int $totalChunks, ?string $mimeType = null, ?int $parentId = null, ?string $disk = null): FileUpload
    {
        $fileName = PlainTextSanitizerService::sanitize($fileName) ?? '';
        SafeFileNameService::assertAllowed($fileName, 'file_name');
        ForbiddenUploadExtensionService::assertAllowed($fileName, 'file_name');

        $uploadId = bin2hex(random_bytes(32));
        $expiresAt = now()->addHours(24);

        return DB::transaction(function () use ($uploadId, $fileName, $totalSize, $totalChunks, $mimeType, $parentId, $disk, $expiresAt) {
            return FileUpload::query()->create([
                'upload_id' => $uploadId,
                'file_name' => $fileName,
                'mime_type' => $mimeType,
                'total_size' => $totalSize,
                'total_chunks' => $totalChunks,
                'uploaded_chunks' => 0,
                // Where the file goes if its folder stays as it is; completion decides again.
                'disk' => FilesDiskService::forEffectivePrivacy($this->privacyDisks->lockInheritedPrivacy($parentId), $disk),
                'parent_id' => $parentId,
                'chunks_info' => [],
                'expires_at' => $expiresAt,
            ]);
        });
    }

    /**
     * Persist one chunk for an in-progress upload session.
     *
     * @throws \RuntimeException When the session expired or is already complete
     * @throws \InvalidArgumentException When chunk index is out of range
     */
    public function uploadChunk(string $uploadId, int $chunkIndex, UploadedFile $chunk): void
    {
        $fileUpload = FileUpload::query()->where('upload_id', $uploadId)->firstOrFail();

        if ($fileUpload->isExpired()) {
            throw new \RuntimeException('Upload session has expired.');
        }

        if ($fileUpload->isComplete()) {
            throw new \RuntimeException('All chunks have already been uploaded.');
        }

        if ($chunkIndex < 0 || $chunkIndex >= $fileUpload->total_chunks) {
            throw new \InvalidArgumentException("Invalid chunk index: {$chunkIndex}");
        }

        DB::transaction(function () use ($fileUpload, $uploadId, $chunkIndex, $chunk) {
            // Parts sent at the same time must not undo each other's progress.
            $fileUpload = FileUpload::query()->lockForUpdate()->findOrFail($fileUpload->id);

            $disk = $this->chunkDisk($fileUpload);
            $path = $this->getChunkPath($uploadId, $chunkIndex);
            // Object stores replace an object at once or not at all; a local write can stop half-way.
            $isStored = FilesDiskService::isLocalAssetsFamily($disk)
                ? $this->storage->putWhole(Storage::disk($disk), $path, $chunk->getContent())
                : Storage::disk($disk)->put($path, $chunk->getContent());

            if (! $isStored) {
                throw new \RuntimeException("Chunk {$chunkIndex} could not be stored.");
            }

            $chunksInfo = $fileUpload->chunks_info ?? [];
            $chunksInfo[$chunkIndex] = [
                'uploaded_at' => now()->toIso8601String(),
            ];

            $fileUpload->chunks_info = $chunksInfo;
            $fileUpload->uploaded_chunks = count($chunksInfo);
            $fileUpload->save();
        });
    }

    /**
     * Merge uploaded chunks into a final file record.
     *
     * @throws \RuntimeException When session expired, incomplete, or merge fails
     */
    public function completeChunkUpload(string $uploadId): File
    {
        $fileUpload = FileUpload::query()->where('upload_id', $uploadId)->firstOrFail();

        ForbiddenUploadExtensionService::assertAllowed((string) $fileUpload->file_name, 'file_name');

        if ($fileUpload->isExpired()) {
            throw new \RuntimeException('Upload session has expired.');
        }

        if (! $fileUpload->isComplete()) {
            throw new \RuntimeException('Not all chunks have been uploaded.');
        }

        $localTemp = tempnam(sys_get_temp_dir(), 'externa-chunk-');
        if ($localTemp === false) {
            throw new \RuntimeException('Failed to create temporary merge file.');
        }

        try {
            $finalFile = fopen($localTemp, 'wb');
            if ($finalFile === false) {
                throw new \RuntimeException('Failed to open temporary merge file.');
            }

            $hashContext = hash_init('sha256');
            $maxBytes = $this->filesSettings->filesMaxUploadBytes();
            $mergedBytes = 0;

            try {
                for ($i = 0; $i < $fileUpload->total_chunks; $i++) {
                    $chunkPath = $this->getChunkPath($uploadId, $i);
                    // Sessions started by an older release kept their chunks on the disk of the file.
                    $chunkContent = Storage::disk($this->chunkDisk($fileUpload))->get($chunkPath)
                        ?? Storage::disk($fileUpload->disk)->get($chunkPath)
                        // externa:migrate-private-files-disk may have moved it between the two reads.
                        ?? Storage::disk($this->chunkDisk($fileUpload))->get($chunkPath);
                    if ($chunkContent === null) {
                        throw new \RuntimeException("Chunk {$i} is missing.");
                    }

                    $mergedBytes += strlen($chunkContent);
                    UploadSizeLimiterService::assertWithinCap($maxBytes, $mergedBytes, 'total_size');

                    if ($mergedBytes > $fileUpload->total_size) {
                        throw ValidationException::withMessages(['total_size' => __('The uploaded data does not match the declared size.')]);
                    }

                    if (fwrite($finalFile, $chunkContent) !== strlen($chunkContent)) {
                        throw new \RuntimeException('Failed to write the merged file.');
                    }

                    hash_update($hashContext, $chunkContent);
                }
            } finally {
                fclose($finalFile);
            }

            if ($mergedBytes !== $fileUpload->total_size) {
                throw ValidationException::withMessages(['total_size' => __('The uploaded data does not match the declared size.')]);
            }

            $fileHash = hash_final($hashContext);

            // Always re-sniff; client mime_type is a hint only. Magic uses ≤16 bytes.
            $sniffed = MimeTypeValidatorService::assertAllowedPath(
                (string) $fileUpload->file_name,
                $localTemp,
                'file_name',
            );
            $mimeType = SafeUploadMimeService::assertFilePoolAllowed(
                (string) $fileUpload->file_name,
                $sniffed,
                'file_name',
            );

            // The session goes in the same transaction: when storing fails, completing can be tried again.
            $file = DB::transaction(function () use ($fileUpload, $localTemp, $mimeType, $fileHash, $mergedBytes): File {
                FileUpload::query()->lockForUpdate()->findOrFail($fileUpload->id)->delete();

                return $this->uploads->createFile(
                    $localTemp,
                    (string) $fileUpload->file_name,
                    $mimeType,
                    $fileHash,
                    $mergedBytes,
                    $fileUpload->parent_id,
                    $fileUpload->disk,
                );
            });

            $this->cleanupChunks($fileUpload);
            $this->uploads->dispatchThumbnailWarmup($file);

            return $file;
        } catch (ValidationException $exception) {
            // The content itself is refused: another attempt cannot succeed.
            $this->cleanupChunks($fileUpload);

            throw $exception;
        } finally {
            if (is_file($localTemp)) {
                @unlink($localTemp);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUploadStatus(string $uploadId): ?array
    {
        $fileUpload = FileUpload::query()->where('upload_id', $uploadId)->first();

        if (! $fileUpload || $fileUpload->isExpired()) {
            return null;
        }

        $chunksInfo = $fileUpload->chunks_info ?? [];

        return [
            'upload_id' => $fileUpload->upload_id,
            'file_name' => $fileUpload->file_name,
            'total_chunks' => $fileUpload->total_chunks,
            'uploaded_chunks' => $fileUpload->uploaded_chunks,
            'uploaded_chunk_indices' => array_keys($chunksInfo),
            'expires_at' => $fileUpload->expires_at->toIso8601String(),
        ];
    }

    /**
     * Remove expired partial upload sessions and their chunk storage. Returns count cleaned, or found on a dry run.
     */
    public function cleanupStaleUploads(?Carbon $before = null, bool $isDryRun = false): int
    {
        $before ??= now();
        $staleQuery = FileUpload::query()->where('expires_at', '<', $before);

        if ($isDryRun) {
            return $staleQuery->count();
        }

        $staleUploads = $staleQuery->lazyById();

        $cleanedCount = 0;

        foreach ($staleUploads as $fileUpload) {
            $this->cleanupChunks($fileUpload);
            $fileUpload->delete();
            $cleanedCount++;
        }

        return $cleanedCount;
    }

    private function getChunkPath(string $uploadId, int $chunkIndex): string
    {
        return "chunks/{$uploadId}/chunk_{$chunkIndex}";
    }

    /** Unfinished uploads have no access of their own yet, so they never wait on the public disk. */
    private function chunkDisk(FileUpload $fileUpload): string
    {
        return FilesDiskService::forEffectivePrivacy(true, $fileUpload->disk);
    }

    private function cleanupChunks(FileUpload $fileUpload): void
    {
        foreach (array_unique([$this->chunkDisk($fileUpload), $fileUpload->disk]) as $disk) {
            // Ignore cleanup errors, but keep them visible in the error tracker.
            rescue(function () use ($fileUpload, $disk): void {
                if (! Storage::disk($disk)->deleteDirectory("chunks/{$fileUpload->upload_id}")) {
                    throw new \RuntimeException("The chunks of upload {$fileUpload->id} could not be removed from the disk [{$disk}].");
                }
            });
        }
    }
}
