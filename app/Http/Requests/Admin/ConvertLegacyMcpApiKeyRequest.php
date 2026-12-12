<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * Authorize converting a migrated MCP-only key. Converting opens the public API to the key's
 * scopes, so the administrator must hold each of them, as when issuing a key.
 */
class ConvertLegacyMcpApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $apiKey = $this->route('apiKey');

        abort_unless($apiKey instanceof ApiKey && Gate::allows('convertLegacyMcp', $apiKey), 403);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var ApiKey $apiKey */
            $apiKey = $this->route('apiKey');
            $actor = $this->user();

            foreach (ApiKey::legacyMcpResourceScopes($apiKey->scopes) as $scope) {
                if (! $actor instanceof User || ! app(EffectivePermissionResolverService::class)->canGrantScope($actor, $scope)) {
                    $validator->errors()->add('scopes', __('You cannot issue a key with the :scope scope: you do not hold it yourself.', [
                        'scope' => $scope->value,
                    ]));
                }
            }
        }];
    }
}
