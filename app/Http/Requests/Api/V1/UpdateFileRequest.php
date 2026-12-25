<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\File;
use App\Rules\SafeDownloadNameRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Validates `PATCH /api/v1/files/{id}`: a partial update of the name and descriptive metadata.
 *
 * Every field is `sometimes`, so only the keys the client sends are validated and written.
 */
class UpdateFileRequest extends FormRequest
{
    private ?File $targetFile = null;

    /**
     * Role file ACL ∩ key scopes must allow updating files (403), then the file must exist (404)
     * and, when private, be visible to the caller (403).
     */
    public function authorize(): bool
    {
        Gate::authorize('update', File::class);

        $file = File::query()->find((int) $this->route('id'));
        if ($file === null) {
            abort(404);
        }

        Gate::authorize('update', $file);

        $this->targetFile = $file;

        return true;
    }

    /**
     * @return array<string, list<string|SafeDownloadNameRule>>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'download_name' => ['sometimes', 'nullable', 'string', 'max:255', new SafeDownloadNameRule],
            'focal_point_x' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'focal_point_y' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'name' => ['sometimes', 'string', 'max:255'],
        ];
    }

    /**
     * The `{id}` file found in `authorize()`.
     */
    public function targetFile(): File
    {
        if ($this->targetFile === null) {
            abort(404);
        }

        return $this->targetFile;
    }
}
