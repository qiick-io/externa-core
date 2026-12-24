<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FileAccessEnum;
use App\Enums\FileTypeEnum;
use App\Services\Files\FileAccessPropagationService;
use App\Traits\LogsApplicationActivityTrait;
use Carbon\CarbonImmutable;
use Database\Factories\FileFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Tags\HasTags;
use Spatie\Tags\Tag;

/**
 * File or folder node in the hierarchical file manager with versioning and tags.
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $organisation_id
 * @property int|null $parent_id
 * @property FileTypeEnum $type
 * @property FileAccessEnum|null $access null = inherit from nearest ancestor
 * @property string|null $effective_access denormalized resolved public|private
 * @property string $name
 * @property string|null $title
 * @property string|null $description
 * @property string|null $location
 * @property string|null $download_name
 * @property string $path
 * @property string $disk
 * @property string|null $storage_path
 * @property string|null $hash
 * @property string|null $mime_type
 * @property string|null $extension
 * @property int|null $size
 * @property int|null $width
 * @property int|null $height
 * @property array<string, mixed>|null $meta
 * @property float|null $focal_point_x
 * @property float|null $focal_point_y
 * @property float|null $translate_x
 * @property float|null $translate_y
 * @property float|null $scale
 * @property int|null $current_version_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read File|null $parent
 * @property-read Collection<int, File> $children
 * @property-read Collection<int, Tag> $tags
 * @property-read FileVersion|null $currentVersion
 * @property bool|null $is_favorited
 */
class File extends Model
{
    /** @use HasFactory<FileFactory> */
    use HasFactory;

    use HasTags;
    use LogsApplicationActivityTrait;
    use SoftDeletes;

    protected $table = 'files';

    /**
     * @var list<string>
     */
    protected $with = ['currentVersion'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'parent_id',
        'type',
        'access',
        'name',
        'title',
        'description',
        'location',
        'download_name',
        'path',
        'disk',
        'storage_path',
        'mime_type',
        'extension',
        'size',
        'width',
        'height',
        'meta',
        'hash',
        'current_version_id',
        'focal_point_x',
        'focal_point_y',
        'translate_x',
        'translate_y',
        'scale',
    ];

    /**
     * Assign a UUID before the first save when none is provided.
     */
    protected static function booted(): void
    {
        static::creating(function (File $file): void {
            if (empty($file->uuid)) {
                $file->uuid = (string) Str::uuid();
            }

            if ($file->getConnection()->getSchemaBuilder()->hasColumn($file->getTable(), 'organisation_id')) {
                $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
                $file->organisation_id ??= is_string($teamId) ? $teamId : Organisation::DEFAULT_ID;
            }
        });

        static::saving(function (File $file): void {
            if (
                $file->exists
                && ! $file->isDirty(['access', 'parent_id'])
                && ($file->attributes['effective_access'] ?? null) !== null
            ) {
                return;
            }

            app(FileAccessPropagationService::class)->apply($file);
        });

        static::saved(function (File $file): void {
            if (! $file->wasChanged(['access', 'parent_id'])) {
                return;
            }

            if (! $file->isFolder()) {
                return;
            }

            app(FileAccessPropagationService::class)->refreshDescendants($file);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'type' => FileTypeEnum::class,
            'access' => FileAccessEnum::class,
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'focal_point_x' => 'float',
            'focal_point_y' => 'float',
            'translate_x' => 'float',
            'translate_y' => 'float',
            'scale' => 'float',
        ];
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(File::class, 'parent_id');
    }

    /**
     * @return HasMany<File, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(File::class, 'parent_id');
    }

    /**
     * @return HasMany<FileVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(FileVersion::class)->orderByDesc('created_at');
    }

    /**
     * @return BelongsTo<FileVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(FileVersion::class, 'current_version_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'file_favorites')->withTimestamps();
    }

    /**
     * Whether this node is a folder.
     */
    public function isFolder(): bool
    {
        return $this->type === FileTypeEnum::Folder;
    }

    /**
     * Whether this node is a stored file (not a folder).
     */
    public function isFile(): bool
    {
        return $this->type === FileTypeEnum::File;
    }

    /**
     * Resolved visibility. Prefers denormalized `effective_access`; falls back to
     * walking `access` / `parent_id` (null override inherits; root defaults public).
     */
    public function effectiveAccess(): FileAccessEnum
    {
        $stored = $this->attributes['effective_access'] ?? null;
        if (is_string($stored) && $stored !== '') {
            return FileAccessEnum::from($stored);
        }

        return app(FileAccessPropagationService::class)->compute($this);
    }

    public function isEffectivelyPrivate(): bool
    {
        return $this->effectiveAccess() === FileAccessEnum::Private;
    }

    /**
     * Filename used for downloads, preferring download_name when set. An earlier release stored
     * download names with a slash, which a response header cannot carry.
     */
    public function downloadFilename(): string
    {
        return str_replace(['/', '\\'], '_', $this->download_name ?: $this->name);
    }

    /**
     * Compute the display path from parent hierarchy and name.
     */
    public function calculatePath(): string
    {
        if ($this->parent_id === null) {
            return '/'.$this->name;
        }

        $parent = $this->parent;
        if (! $parent) {
            return '/'.$this->name;
        }

        $parentPath = $parent->path;
        if ($parentPath === '/') {
            return '/'.$this->name;
        }

        return rtrim($parentPath, '/').'/'.$this->name;
    }
}
