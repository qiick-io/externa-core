<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Validates the selected human and optional confirmation from the preview response. */
final class ReplaceApiKeyServicePrincipalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User && Gate::allows('create', ApiKey::class)
            && app(EffectivePermissionResolverService::class)->isSuperAdmin($actor);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'root_user_id' => ['required', 'integer', 'min:1'],
            'confirmation' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }
}
