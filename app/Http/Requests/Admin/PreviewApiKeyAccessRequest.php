<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Data\Api\ApiKeyPreviewData;
use App\Enums\ApiKeyScopeEnum;
use Illuminate\Support\Arr;

/** Apply the issuing actor, owner and role rules to the live drawer selection. */
final class PreviewApiKeyAccessRequest extends StoreApiKeyRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...Arr::only(parent::rules(), ['owner_id', 'role_id', 'collection_slugs', 'collection_slugs.*', 'scopes.*']),
            'scopes' => ['sometimes', 'array', 'list', 'max:'.count(ApiKeyScopeEnum::cases())],
        ];
    }

    public function selection(int $issuerId): ApiKeyPreviewData
    {
        /** @var list<string> $scopes */
        $scopes = $this->validated('scopes', []);
        /** @var list<string>|null $collections */
        $collections = $this->validated('collection_slugs');

        return new ApiKeyPreviewData(
            (int) $this->validated('role_id'),
            (int) ($this->validated('owner_id') ?? $issuerId),
            $scopes,
            $collections,
        );
    }
}
