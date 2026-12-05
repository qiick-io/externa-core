<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Enums\ApiKeyScopeEnum;
use App\Http\Requests\Admin\StoreApiKeyRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\ValidatedInput;

/**
 * Input for `CreateApiKeyAction`: a new key as {@see StoreApiKeyRequest} validated it.
 */
final readonly class ApiKeyData
{
    /**
     * @param  list<string>|null  $collectionSlugs  null = every collection the role may reach
     * @param  list<ApiKeyScopeEnum>  $scopes  one per resource, the highest held
     * @param  list<string>|null  $ipAllowlist  null = every address
     */
    public function __construct(
        public string $name,
        public int $roleId,
        public ?int $ownerId,
        public User $creator,
        public ?array $collectionSlugs,
        public array $scopes,
        public ?array $ipAllowlist,
        public ?int $rateLimitPerMinute,
        public CarbonImmutable $expiresAt,
    ) {}

    /**
     * The owner defaults to the creator: a key always acts as someone, and MCP refuses
     * ownerless keys.
     */
    public static function fromValidated(User $creator, ValidatedInput $validated): self
    {
        return new self(
            name: $validated->string('name')->toString(),
            roleId: $validated->integer('role_id'),
            ownerId: $validated->filled('owner_id') ? $validated->integer('owner_id') : $creator->id,
            creator: $creator,
            collectionSlugs: self::stringList($validated, 'collection_slugs'),
            scopes: ApiKeyScopeEnum::highestPerResource(array_map(
                ApiKeyScopeEnum::from(...),
                $validated->array('scopes'),
            )),
            ipAllowlist: self::stringList($validated, 'ip_allowlist'),
            rateLimitPerMinute: $validated->filled('rate_limit_per_minute') ? $validated->integer('rate_limit_per_minute') : null,
            expiresAt: CarbonImmutable::parse($validated->string('expires_at')->toString())->utc(),
        );
    }

    /**
     * Preserve the difference between an omitted restriction and an empty list.
     *
     * @return list<string>|null
     */
    private static function stringList(ValidatedInput $validated, string $key): ?array
    {
        if ($validated->input($key) === null) {
            return null;
        }

        return array_map(static fn (string $value): string => $value, array_values($validated->array($key)));
    }
}
