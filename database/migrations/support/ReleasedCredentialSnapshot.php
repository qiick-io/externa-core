<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use App\Data\Api\CredentialCeilingData;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only credential shape at the 1.6 human-owner import. It excludes
 * current credential relationships, model events and token lifecycle rules.
 *
 * @property int $id
 * @property string $uuid
 * @property int $role_id
 * @property int $owner_id
 * @property string|null $organisation_id
 * @property string|null $owner_principal_id
 * @property string|null $oauth_client_id
 * @property CarbonInterface|null $revoked_at
 * @property CarbonInterface|null $expires_at
 * @property list<mixed>|null $collection_slugs
 * @property mixed $scopes
 */
final class ReleasedCredentialSnapshot extends Model
{
    protected $table = 'api_keys';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'collection_slugs' => 'array',
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Only SQL NULL means every collection. A stored value that does not decode to a list limits
     * the imported ceiling to none.
     *
     * @return list<mixed>|null
     */
    public static function storedCollectionSlugs(?string $stored): ?array
    {
        if ($stored === null) {
            return null;
        }

        $slugs = json_decode($stored, true);

        return is_array($slugs) ? array_values($slugs) : [];
    }

    /** @return Attribute<list<mixed>|null, never> */
    protected function collectionSlugs(): Attribute
    {
        return Attribute::get(self::storedCollectionSlugs(...));
    }

    /** The historical import attributes its audit rows to the same credential type. */
    public function getMorphClass(): string
    {
        return 'App\\Models\\ApiKey';
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && ! ($this->expires_at?->isPast() ?? false);
    }

    public function allowsCollectionSlug(string $slug): bool
    {
        if ($this->collection_slugs === null) {
            return true;
        }

        $allowedSlugs = array_filter(array_map(
            static fn (mixed $value): string => strtolower(trim((string) $value)),
            $this->collection_slugs,
        ));

        return in_array(strtolower($slug), $allowedSlugs, true);
    }

    /** @return list<string> */
    public function collectionActions(): array
    {
        $scopes = $this->legacyScopes();

        return in_array('collections:write', $scopes, true)
            ? ['create', 'read', 'update', 'delete']
            : (in_array('collections:read', $scopes, true) ? ['read'] : []);
    }

    public function ceilingFor(string $rolePublicId): CredentialCeilingData
    {
        $scopes = $this->legacyScopes();
        $fileActions = in_array('files:write', $scopes, true)
            ? ['read', 'create', 'update', 'delete']
            : (in_array('files:read', $scopes, true) ? ['read'] : []);

        return new CredentialCeilingData($this->uuid, $rolePublicId, $this->collectionActions(), $fileActions, $this->collection_slugs);
    }

    /** @return list<string> */
    private function legacyScopes(): array
    {
        $knownScopes = ['collections:read', 'collections:write', 'files:read', 'files:write', 'mcp:read', 'mcp:write'];
        $scopes = $this->scopes;

        if (! is_array($scopes) || ! array_is_list($scopes)) {
            return [];
        }

        $validated = array_values(array_filter($scopes, fn (mixed $scope): bool => in_array($scope, $knownScopes, true)));

        return count($validated) === count($scopes) ? array_values(array_filter($validated, is_string(...))) : [];
    }
}
