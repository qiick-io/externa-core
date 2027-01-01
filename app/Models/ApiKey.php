<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\ApiKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Qiick\Access\Principals\Principal;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Project API key authenticated via Bearer token; permissions come from role_id.
 *
 * What the key may do is the role, narrowed by its `scopes` (`<resource>:<read|write>`, see
 * {@see ApiKeyScopeEnum}) and by the optional `collection_slugs` allowlist, and capped by its
 * owner's own permissions. The token is `ext_<live|test>_<id><secret>`: `key_prefix` holds the
 * public `ext_<env>_<id>` part, `key_hash` the SHA-256 of the full token. Keys issued before
 * 1.5.0 keep their `ek_<40 characters>` token, with its first 12 characters as `key_prefix`.
 *
 * A row with `oauth_client_id` is not an API key but an OAuth grant to a remote MCP client (#802):
 * what its owner approved on the consent screen, held in the same columns so an access token and
 * an API key reach every decision through the same code. A grant has no usable bearer secret: its
 * `key_prefix` is not token-shaped and {@see ApiKeyAuthenticatorService::findByToken()} skips it.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $key_prefix
 * @property string $key_hash
 * @property string|null $legacy_review_key_hash
 * @property string|null $previous_key_hash
 * @property Carbon|null $previous_key_valid_until
 * @property int $role_id
 * @property int|null $owner_id
 * @property string|null $organisation_id
 * @property string|null $owner_principal_id
 * @property string|null $ceiling_principal_id
 * @property int $ceiling_version
 * @property bool $has_legacy_unverified_owner
 * @property bool $has_resource_mcp_access
 * @property bool $is_legacy_mcp_only
 * @property int|null $created_by
 * @property string|null $oauth_client_id
 * @property list<string>|null $collection_slugs
 * @property list<string>|null $scopes
 * @property list<string>|null $ip_allowlist
 * @property int|null $rate_limit_per_minute
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 */
class ApiKey extends Model
{
    /** @use HasFactory<ApiKeyFactory> */
    use HasFactory;

    use LogsApplicationActivityTrait;

    /** Product marker of every token this app issues (fleet: `ext`, `exc`, `ins`, `sig`). */
    public const string TOKEN_PRODUCT_PREFIX = 'ext';

    /**
     * Current token shape, for secret scanners too:
     * `ext_<live|test>_` + 8-character public id + at least 32-character secret, base62.
     */
    public const string TOKEN_PATTERN = '/^(?<prefix>ext_(?:live|test)_[A-Za-z0-9]{8})[A-Za-z0-9]{32,}$/D';

    /** Tokens issued before 1.5.0: `ek_` + 40 characters, the first 12 of the token as prefix. */
    public const string LEGACY_TOKEN_PATTERN = '/^(?<prefix>ek_[A-Za-z0-9]{9})[A-Za-z0-9]{31}$/D';

    private const string LEGACY_TOKEN_PRODUCT_PREFIX = 'ek_';

    private const int LEGACY_TOKEN_LENGTH = 43;

    private const int TOKEN_ID_LENGTH = 8;

    private const int TOKEN_SECRET_LENGTH = 32;

    /** The first 12 bytes of an IPv4-mapped IPv6 address (`::ffff:0:0/96`, RFC 4291 §2.5.5.2). */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** Bits of the `::ffff:0:0/96` prefix: a mapped CIDR of /n, n > 96, is an IPv4 CIDR of /(n − 96). */
    private const int IPV4_MAPPED_PREFIX_BITS = 96;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'name',
        'key_prefix',
        'key_hash',
        'previous_key_hash',
        'previous_key_valid_until',
        'role_id',
        'collection_slugs',
        'scopes',
        'ip_allowlist',
        'rate_limit_per_minute',
        'expires_at',
        'last_used_at',
        'last_used_ip',
        'revoked_at',
        'created_by',
        'owner_id',
        'oauth_client_id',
    ];

    /** New credentials use resource scopes. Existing rows get the conservative database default. */
    protected $attributes = ['has_resource_mcp_access' => true];

    /** @var list<string> */
    protected $hidden = [
        'key_hash',
        'previous_key_hash',
        'legacy_review_key_hash',
        'has_resource_mcp_access',
        'revoked_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'collection_slugs' => 'array',
            'scopes' => 'array',
            'ip_allowlist' => 'array',
            'rate_limit_per_minute' => 'integer',
            'ceiling_version' => 'integer',
            'has_legacy_unverified_owner' => 'boolean',
            'has_resource_mcp_access' => 'boolean',
            'is_legacy_mcp_only' => 'boolean',
            'expires_at' => 'datetime',
            'previous_key_valid_until' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'revoked_by' => 'integer',
        ];
    }

    /**
     * The scopes this key holds, one per resource. Fails closed: a stored value that does not
     * parse as a list of known scopes yields none ({@see ApiKeyScopeEnum::parseStored()}).
     *
     * @return list<ApiKeyScopeEnum>
     */
    public function grantedScopes(): array
    {
        return ApiKeyScopeEnum::highestPerResource(ApiKeyScopeEnum::parseStored($this->scopes));
    }

    /**
     * A 1.5.x key whose only scopes were `mcp:read` / `mcp:write`, marked by the upgrade. It holds
     * no resource scope, exactly as in 1.5.x, but is still admitted where 1.5.x admitted it
     * ({@see ApiKeyAuthenticatorService::authorizeCredential()}). Read without the strict-model
     * guard: upgrade migrations load keys before the column exists.
     */
    public function isLegacyMcpOnly(): bool
    {
        return (bool) ($this->attributes['is_legacy_mcp_only'] ?? false);
    }

    /**
     * Whether this key passes a check for the required scope (`write` satisfies `read`).
     */
    public function hasScope(ApiKeyScopeEnum $requiredScope): bool
    {
        foreach ($this->grantedScopes() as $grantedScope) {
            if ($grantedScope->satisfies($requiredScope)) {
                return true;
            }
        }

        return false;
    }

    /** Credentials from older writers can use MCP only if they already carried a channel scope. */
    public function hasMcpAccess(): bool
    {
        return $this->has_resource_mcp_access === true
            || in_array(ApiKeyScopeEnum::LEGACY_MCP_READ, $this->scopes ?? [], true)
            || in_array(ApiKeyScopeEnum::LEGACY_MCP_WRITE, $this->scopes ?? [], true);
    }

    /** A legacy explicitly read-only MCP consent must never silently become write consent. */
    public function allowsMcpScope(ApiKeyScopeEnum $requiredScope): bool
    {
        return $this->hasMcpAccess()
            && $this->hasScope($requiredScope)
            && (! $requiredScope->isWrite()
                || ! in_array(ApiKeyScopeEnum::LEGACY_MCP_READ, $this->scopes ?? [], true)
                || in_array(ApiKeyScopeEnum::LEGACY_MCP_WRITE, $this->scopes ?? [], true));
    }

    /**
     * The stored collection limit. Only SQL NULL means every collection: the `array` cast reads a
     * value that does not decode as null, so such a value is read here as a limit to none.
     *
     * @return Attribute<list<string>|null, never>
     */
    protected function collectionSlugs(): Attribute
    {
        return Attribute::get(static function (?string $stored): ?array {
            if ($stored === null) {
                return null;
            }

            $slugs = json_decode($stored, true);

            return is_array($slugs) ? array_values(array_filter($slugs, is_string(...))) : [];
        });
    }

    /**
     * Whether this key may touch the given collection slug.
     * null collection_slugs = unrestricted (legacy).
     */
    public function allowsCollectionSlug(string $slug): bool
    {
        $slugs = $this->normalizedCollectionSlugs();

        return $slugs === null || in_array(strtolower($slug), $slugs, true);
    }

    /** @return list<string>|null Null preserves unrestricted legacy keys. */
    public function normalizedCollectionSlugs(): ?array
    {
        $slugs = $this->collection_slugs;

        return $slugs === null ? null : array_values(array_filter(array_map(
            static fn (mixed $value): string => is_string($value) ? strtolower(trim($value)) : '',
            $slugs,
        )));
    }

    /** Inspect the stored entries before the accessor filters out values that cannot grant access. */
    public function hasInvalidCollectionSlugEntries(): bool
    {
        $storedSlugs = $this->getRawOriginal('collection_slugs');
        $slugs = is_string($storedSlugs) ? json_decode($storedSlugs, true) : $storedSlugs;

        return is_array($slugs) && array_any($slugs, static fn (mixed $slug): bool => ! is_string($slug));
    }

    /**
     * Whether this key's scopes allow the collection action: `collections:read` for reading
     * items, `collections:write` for everything else. The role and the owner ceiling are
     * checked elsewhere ({@see CollectionPermissionEnforcerService}).
     */
    public function allowsCollectionAction(CollectionPermissionActionEnum $action): bool
    {
        return $this->hasScope(ApiKeyScopeEnum::forCollectionAction($action));
    }

    /**
     * Whether this key's scopes allow the file action: `files:read` for `read` and
     * `read_private`, `files:write` for everything else.
     */
    public function allowsFileAction(FilePermissionActionEnum $action): bool
    {
        return $this->hasScope(ApiKeyScopeEnum::forFileAction($action));
    }

    public function canReadFiles(): bool
    {
        return $this->allowsFileAction(FilePermissionActionEnum::Read);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept(['key_hash', 'previous_key_hash', 'legacy_review_key_hash', 'revoked_by']);
    }

    protected static function booted(): void
    {
        static::updating(function (ApiKey $key): void {
            if ($key->getRawOriginal('legacy_review_key_hash') !== null && $key->isDirty([
                'key_hash', 'owner_id', 'role_id', 'scopes', 'collection_slugs', 'ip_allowlist', 'has_resource_mcp_access', 'revoked_at',
            ])) {
                $key->legacy_review_key_hash = null;
            }
        });

        static::creating(function (ApiKey $key): void {
            if ($key->uuid === null || $key->uuid === '') {
                $key->uuid = (string) Str::uuid();
            }

            if ($key->getConnection()->getSchemaBuilder()->hasColumn($key->getTable(), 'organisation_id')) {
                $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
                $key->organisation_id ??= is_string($teamId) ? $teamId : Organisation::DEFAULT_ID;
            }
        });
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Permission-ceiling owner (MCP requires this for key-based auth — see #121).
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<Principal, $this> */
    public function ownerPrincipal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'owner_principal_id');
    }

    /** @return BelongsTo<Principal, $this> */
    public function ceilingPrincipal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'ceiling_principal_id');
    }

    /**
     * The remote MCP client this grant was approved for; only set on OAuth grant rows.
     *
     * @return BelongsTo<Client, $this>
     */
    public function oauthClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'oauth_client_id');
    }

    /**
     * Whether this row is an OAuth grant to a remote MCP client rather than an API key.
     */
    public function isOAuthGrant(): bool
    {
        return $this->oauth_client_id !== null;
    }

    /**
     * Only API keys, without the OAuth grant rows: the key list, rotation and bearer lookup.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeIssuedKeys(Builder $query): Builder
    {
        return $query->whereNull('oauth_client_id');
    }

    /** A key is deferred only while it still uses the secret recorded at upgrade. */
    public function isLegacyReviewCandidate(): bool
    {
        return $this->owner_id !== null && ! $this->isOAuthGrant()
            && $this->getRawOriginal('legacy_review_key_hash') === $this->key_hash;
    }

    /**
     * List only the frozen credentials that still have their original secret.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function legacyReviewCandidates(Builder $query): void
    {
        $query->issuedKeys()->whereNotNull('owner_id')->whereColumn('legacy_review_key_hash', 'key_hash');
    }

    /**
     * Whether this key has an owner binding (MCP rejects ownerless keys).
     */
    public function hasOwner(): bool
    {
        return $this->owner_id !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    /**
     * Whether the secret replaced by the last rotation still authenticates (grace window).
     */
    public function isPreviousSecretValid(): bool
    {
        return $this->previous_key_hash !== null
            && $this->previous_key_valid_until !== null
            && $this->previous_key_valid_until->isFuture();
    }

    /**
     * Whether `$ip` is allowed by this key's `ip_allowlist`.
     *
     * An empty or null allowlist allows every address. The stored JSON is decoded here because the
     * `array` cast reads a value that does not decode as null: such a value, a JSON `null`, a
     * lone string or an empty object allows no address. Matching uses
     * {@see IpUtils::checkIp()} so IPv4 and IPv6 single addresses and CIDRs work;
     * a malformed entry never matches (fail closed). An IPv4-mapped IPv6 address
     * (`::ffff:203.0.113.5`, which dual-stack sockets and proxies present) is the
     * same host as its IPv4 form, on either side: the client and each entry are also
     * compared in their unwrapped IPv4 form, so a mapped entry matches an IPv4 client.
     * The raw comparison stays, so no address allowed before is refused now.
     */
    public function allowsIp(string $ip): bool
    {
        $storedAllowlist = $this->getAttributes()['ip_allowlist'] ?? null;
        $allowlist = $storedAllowlist === null ? [] : json_decode((string) $storedAllowlist);

        if ($allowlist === []) {
            return true;
        }

        if (! is_array($allowlist) && ! is_object($allowlist)) {
            return false;
        }

        $unmappedIp = self::unmappedIpv4($ip);

        foreach ((array) $allowlist as $entry) {
            if (! is_string($entry) || $entry === '') {
                continue;
            }

            if (IpUtils::checkIp($ip, $entry) || IpUtils::checkIp($unmappedIp, self::unmappedIpv4Entry($entry))) {
                return true;
            }
        }

        return false;
    }

    /** The dotted IPv4 form of an IPv4-mapped IPv6 address; any other value unchanged. */
    private static function unmappedIpv4(string $address): string
    {
        $binary = @inet_pton($address);

        if ($binary === false || strlen($binary) !== 16 || ! str_starts_with($binary, self::IPV4_MAPPED_PREFIX)) {
            return $address;
        }

        return (string) inet_ntop(substr($binary, 12));
    }

    /**
     * An allowlist entry with an IPv4-mapped address or a mapped CIDR longer than /96 as IPv4.
     * A mapped /96 or shorter stays IPv6.
     */
    private static function unmappedIpv4Entry(string $entry): string
    {
        [$subnet, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        $unmappedSubnet = self::unmappedIpv4($subnet);

        if ($unmappedSubnet === $subnet) {
            return $entry;
        }

        if ($bits === null) {
            return $unmappedSubnet;
        }

        // Strictly longer than /96: the whole mapped block would become IPv4 /0 and admit every
        // native IPv4 client, which it never did. It keeps its raw match for mapped clients.
        return ctype_digit($bits) && (int) $bits > self::IPV4_MAPPED_PREFIX_BITS
            ? $unmappedSubnet.'/'.((int) $bits - self::IPV4_MAPPED_PREFIX_BITS)
            : $entry;
    }

    /**
     * Whether `$entry` is a well-formed IPv4/IPv6 address or CIDR for storage.
     *
     * Same parser as {@see allowsIp()}: a value IpUtils cannot match against is refused
     * at input so it never sits inert in the allowlist.
     */
    public static function isValidAllowlistEntry(string $entry): bool
    {
        if ($entry === '') {
            return false;
        }

        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$subnet] = explode('/', $entry, 2);

        if ($subnet === '' || filter_var($subnet, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($subnet, $entry);
    }

    /**
     * Issue a new token: `ext_<live|test>_<id><secret>`, the 8-character public id and the
     * 32-character secret drawn independently from the CSPRNG (`Str::random` reads
     * `random_bytes`), about 190 bits in the secret alone. `prefix` is the public part stored in
     * `key_prefix`; `hash` is the SHA-256 of the full token. The plain token is returned once and
     * never stored.
     *
     * @return array{plain: string, prefix: string, hash: string}
     */
    public static function generateSecret(): array
    {
        $environment = app()->isProduction() ? 'live' : 'test';

        return self::generateSecretWithPrefix(
            sprintf('%s_%s_%s', self::TOKEN_PRODUCT_PREFIX, $environment, Str::random(self::TOKEN_ID_LENGTH)),
        );
    }

    /**
     * Issue a new secret behind an existing public prefix (rotation keeps `key_prefix`). A key
     * issued before 1.5.0 keeps its `ek_` shape, since its prefix is the first 12 characters of
     * that token.
     *
     * @return array{plain: string, prefix: string, hash: string}
     */
    public static function generateSecretWithPrefix(string $keyPrefix): array
    {
        $secretLength = str_starts_with($keyPrefix, self::LEGACY_TOKEN_PRODUCT_PREFIX)
            ? self::LEGACY_TOKEN_LENGTH - strlen($keyPrefix)
            : self::TOKEN_SECRET_LENGTH;
        $plain = $keyPrefix.Str::random($secretLength);

        return [
            'plain' => $plain,
            'prefix' => $keyPrefix,
            'hash' => self::hashSecret($plain),
        ];
    }

    /**
     * SHA-256 of the full presented token. A fast unsalted digest is right for a high-entropy
     * random token: it allows the per-request comparison that a password hash would make slow.
     */
    public static function hashSecret(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * The public `key_prefix` a presented token is looked up by, or null when the token has
     * neither the current nor the legacy shape (such a token matches no key).
     */
    public static function publicPrefixOf(string $presentedToken): ?string
    {
        foreach ([self::TOKEN_PATTERN, self::LEGACY_TOKEN_PATTERN] as $tokenPattern) {
            if (preg_match($tokenPattern, $presentedToken, $tokenParts) === 1) {
                return $tokenParts['prefix'];
            }
        }

        return null;
    }
}
