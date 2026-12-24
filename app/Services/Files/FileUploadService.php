<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileTypeEnum;
use App\Jobs\WarmFileThumbnailJob;
use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileTransformService;
use App\Services\Security\PlainTextSanitizerService;
use App\Services\Settings\ProjectAppearanceService;
use App\Services\Uploads\MimeTypeValidatorService;
use App\Services\Uploads\SafeUploadMimeService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes uploaded bytes into the file pool: single-body uploads, replacements, hash-deduplicated
 * versions, image dimensions and thumbnail warm-up. Chunked uploads reuse these steps.
 */
class FileUploadService
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly FileTreeService $tree,
        private readonly FilePrivacyDiskService $privacyDisks,
        private readonly ProjectAppearanceService $appearance,
    ) {}

    /**
     * Store an uploaded file, deduplicate by hash when possible, and link a version row.
     *
     * Side effects: writes the bytes to the disk (removed when the rows are rolled back), queues a
     * thumbnail warm-up for images and dispatches the `file.created` webhook.
     *
     * @throws ValidationException When the upload is unreadable or its type is not allowed
     */
    public function uploadFile(UploadedFile $uploadedFile, ?int $parentId = null, ?string $disk = null, ?string $name = null): File
    {
        $fileName = PlainTextSanitizerService::sanitize($name ?? $uploadedFile->getClientOriginalName()) ?? '';
        $field = $name !== null ? 'name' : 'file';
        SafeFileNameService::assertAllowed($fileName, $field);
        $absolutePath = $this->absolutePathOfUpload($uploadedFile, $field);
        $sniffed = MimeTypeValidatorService::assertAllowedPath($fileName, $absolutePath, $field);
        $mimeType = SafeUploadMimeService::assertFilePoolAllowed($fileName, $sniffed, $field);

        $file = DB::transaction(fn (): File => $this->createFile(
            $absolutePath,
            $fileName,
            $mimeType,
            $this->hashPathSha256($absolutePath),
            $uploadedFile->getSize() ?: 0,
            $parentId,
            $disk,
        ));

        $this->dispatchThumbnailWarmup($file);
        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.created', $file);

        return $file;
    }

    /**
     * Store a local file on the disk that matches the folder's privacy, and create its rows. Runs
     * in the caller's transaction, which keeps that privacy from changing until it commits.
     */
    public function createFile(string $localPath, string $fileName, ?string $mimeType, string $hash, int $size, ?int $parentId, ?string $disk): File
    {
        $disk = FilesDiskService::forEffectivePrivacy($this->privacyDisks->lockInheritedPrivacy($parentId), $disk);
        [$width, $height, $meta] = $this->extractImageMeta($localPath, $mimeType);

        $file = File::query()->create([
            'parent_id' => $parentId,
            'name' => $fileName,
            'type' => FileTypeEnum::File,
            'path' => '/'.$fileName,
            'disk' => $disk,
            'storage_path' => $this->storage->store($localPath, $fileName, $hash, $disk),
            'mime_type' => $mimeType,
            'extension' => pathinfo($fileName, PATHINFO_EXTENSION) ?: null,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'meta' => $meta,
            'hash' => $hash,
        ]);
        $file->current_version_id = $this->createVersion($file)->id;
        $file->path = $this->tree->calculatePath($file);
        $file->save();

        return $file;
    }

    /**
     * Replace file bytes in storage and register a new version row.
     *
     * Side effects: clears cached transforms, writes the new bytes (removed on failure),
     * queues a thumbnail warm-up for images and dispatches the `file.updated` webhook.
     *
     * @throws \InvalidArgumentException When the target is not a file
     * @throws ValidationException When the upload is unreadable or its type is not allowed
     */
    public function replaceFile(File $file, UploadedFile $uploadedFile): File
    {
        if (! $file->isFile()) {
            throw new \InvalidArgumentException('Only files can be replaced.');
        }

        $absolutePath = $this->absolutePathOfUpload($uploadedFile, 'file');
        $originalName = $uploadedFile->getClientOriginalName();
        $sniffed = MimeTypeValidatorService::assertAllowedPath($originalName, $absolutePath, 'file');
        $mimeType = SafeUploadMimeService::assertFilePoolAllowed($originalName, $sniffed, 'file');
        $this->assertBrandingReplacementIsNotSvg($file, $originalName, $mimeType);
        $fileHash = $this->hashPathSha256($absolutePath);

        $replaced = DB::transaction(function () use ($file, $absolutePath, $mimeType, $fileHash, $uploadedFile): File {
            $file = $this->privacyDisks->lock($file);
            app(FileTransformService::class)->clearTransforms($file);
            // The replaced bytes stay as an earlier version: they follow the file's privacy as well.
            $this->privacyDisks->reconcile($file);
            $disk = FilesDiskService::forEffectivePrivacy($file->isEffectivelyPrivate(), $file->disk);
            [$width, $height, $meta] = $this->extractImageMeta($absolutePath, $mimeType);

            $file->forceFill([
                'disk' => $disk,
                'storage_path' => $this->storage->store($absolutePath, $file->name, $fileHash, $disk),
                'mime_type' => $mimeType,
                'extension' => pathinfo($file->name, PATHINFO_EXTENSION) ?: null,
                'size' => $uploadedFile->getSize() ?: 0,
                'width' => $width,
                'height' => $height,
                'meta' => $meta,
                'hash' => $fileHash,
            ]);
            $file->current_version_id = $this->createVersion($file)->id;
            $file->save();

            return $file->fresh(['tags']);
        });

        $this->dispatchThumbnailWarmup($replaced);
        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.updated', $replaced);

        return $replaced;
    }

    /**
     * SHA-256 of a file on disk without loading the whole blob into a PHP string.
     *
     * @throws ValidationException When the file cannot be hashed
     */
    public function hashPathSha256(string $absolutePath): string
    {
        $hash = hash_file('sha256', $absolutePath);
        if ($hash === false) {
            throw ValidationException::withMessages([
                'file' => [__('Unable to hash uploaded file.')],
            ]);
        }

        return $hash;
    }

    /**
     * Absolute path for an UploadedFile temp body (streaming hash / MIME sniff).
     *
     * @throws ValidationException
     */
    public function absolutePathOfUpload(UploadedFile $uploadedFile, string $field = 'file'): string
    {
        $path = $uploadedFile->getRealPath();
        if ($path === false || $path === '') {
            throw ValidationException::withMessages([
                $field => [__('Unable to read uploaded file.')],
            ]);
        }

        return $path;
    }

    /**
     * Width, height and `meta.dimensions` for images; failures are reported, never thrown.
     *
     * @return array{0: ?int, 1: ?int, 2: array<string, mixed>}
     */
    private function extractImageMeta(string $localPath, ?string $mimeType): array
    {
        if (! $mimeType || ! str_starts_with($mimeType, 'image/')) {
            return [null, null, []];
        }

        $imageInfo = rescue(fn () => getimagesize($localPath), false);

        return $imageInfo === false
            ? [null, null, []]
            : [$imageInfo[0], $imageInfo[1], ['dimensions' => ['width' => $imageInfo[0], 'height' => $imageInfo[1]]]];
    }

    /** Every file has version rows of its own, also when identical uploads share the bytes. */
    private function createVersion(File $file): FileVersion
    {
        return FileVersion::query()->create([
            'file_id' => $file->id,
            ...$file->only(['disk', 'storage_path', 'hash', 'mime_type', 'size', 'width', 'height', 'meta']),
        ]);
    }

    /**
     * Queue a best-effort thumbnail warm-up for raster images.
     *
     * Side effect: dispatches {@see WarmFileThumbnailJob}.
     */
    public function dispatchThumbnailWarmup(File $file): void
    {
        if (! app(FileTransformService::class)->isImage($file)) {
            return;
        }

        WarmFileThumbnailJob::dispatch($file->id);
    }

    /**
     * Assigned branding keeps a stored legacy SVG until it is replaced. A replacement
     * must be raster even when the media pool allows SVG.
     *
     * @throws ValidationException
     */
    private function assertBrandingReplacementIsNotSvg(File $file, string $fileName, string $mimeType): void
    {
        if (! $this->appearance->isAssignedBrandingFile($file)) {
            return;
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (in_array($extension, ['svg', 'svgz'], true) || strtolower($mimeType) === 'image/svg+xml') {
            throw ValidationException::withMessages([
                'file' => [__('Branding files cannot be replaced with an SVG.')],
            ]);
        }
    }
}
