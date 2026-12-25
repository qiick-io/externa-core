<?php

declare(strict_types=1);

namespace Qiick\Standards\Conformance\Support;

/**
 * Product-supplied settings and behaviour hooks for conformance checks.
 *
 * Scalars come from `qiick-standards.json` → `conformance`. Callables come from
 * the repo-owned `tests/Conformance/hooks.php` (synced once, never overwritten).
 *
 * @phpstan-type ConformanceConfig array{
 *     userModel?: class-string,
 *     publicIdColumn?: string,
 *     apiPrefix?: string,
 *     openApiPath?: string,
 *     usesSpatieTeams?: bool,
 *     usesLaravelAccess?: bool,
 *     hasOrganisations?: bool,
 *     hasUserGroups?: bool,
 *     hasPrincipals?: bool,
 *     hasApiKeys?: bool,
 *     hasSettings?: bool,
 *     hasUserIdentities?: bool,
 *     organisationTable?: string,
 *     membershipTable?: string,
 *     settingsTable?: string,
 *     activityTable?: string,
 *     apiKeysTable?: string,
 *     apiKeysPublicIdColumn?: string,
 *     principalsTable?: string,
 *     userIdentitiesTable?: string,
 *     hasPhoneNumbers?: bool,
 *     hasBrandingUploads?: bool,
 * }
 */
final class ConformanceHooks
{
    /**
     * @param ConformanceConfig $config
     * @param array<string, callable> $callables
     */
    public function __construct(
        private readonly array $config,
        private readonly array $callables = [],
    ) {}

    /**
     * Load scalars from qiick-standards.json and callables from hooks.php.
     */
    public static function fromBasePath(string $basePath, ?string $hooksPath = null): self
    {
        $path = $basePath.'/qiick-standards.json';
        $config = [];

        if (is_file($path)) {
            /** @var array{conformance?: ConformanceConfig} $decoded */
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $config = $decoded['conformance'] ?? [];
        }

        $hooksFile = $hooksPath ?? $basePath.'/tests/Conformance/hooks.php';
        $callables = [];

        if (is_file($hooksFile)) {
            /** @var array<string, callable> $loaded */
            $loaded = require $hooksFile;
            $callables = is_array($loaded) ? $loaded : [];
        }

        return new self($config, $callables);
    }

    public function string(string $key, ?string $default = null): ?string
    {
        $value = $this->config[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    public function boolean(string $key, bool $default = false): bool
    {
        $value = $this->config[$key] ?? $default;

        return is_bool($value) ? $value : $default;
    }

    /**
     * @return class-string
     */
    public function userModel(): string
    {
        return $this->string('userModel', 'App\\Models\\User') ?? 'App\\Models\\User';
    }

    public function publicIdColumn(): string
    {
        return $this->string('publicIdColumn', 'public_id') ?? 'public_id';
    }

    public function apiPrefix(): string
    {
        return $this->string('apiPrefix', 'api/v1') ?? 'api/v1';
    }

    public function table(string $key, string $default): string
    {
        return $this->string($key, $default) ?? $default;
    }

    /**
     * @param non-empty-string $key
     */
    public function requireCallable(string $key): void
    {
        $callback = $this->callables[$key] ?? null;

        if (! is_callable($callback)) {
            throw new \RuntimeException(
                "Conformance hook \"{$key}\" is required. Implement it in tests/Conformance/hooks.php or declare a divergence for this check.",
            );
        }

        $callback();
    }

    /**
     * Call a hook that hands the check something of the product's own (API
     * payloads, language tags, validation rules) and return what it gave.
     *
     * @param non-empty-string $key
     */
    public function requireValue(string $key): mixed
    {
        $callback = $this->callables[$key] ?? null;

        if (! is_callable($callback)) {
            throw new \RuntimeException(
                "Conformance hook \"{$key}\" is required. Implement it in tests/Conformance/hooks.php or declare a divergence for this check.",
            );
        }

        return $callback();
    }

    /**
     * Require a behaviour hook that receives a probe and must call {@see ConformanceBehaviourProbe::pass()}
     * after exercising the real product path. An empty no-op stays red.
     *
     * @param non-empty-string $key
     */
    public function requireProved(string $key): void
    {
        $callback = $this->callables[$key] ?? null;

        if (! is_callable($callback)) {
            throw new \RuntimeException(
                "Conformance hook \"{$key}\" is required. Implement it in tests/Conformance/hooks.php or declare a divergence for this check.",
            );
        }

        $probe = new ConformanceBehaviourProbe();
        $callback($probe);

        if (! $probe->hasPassed()) {
            throw new \RuntimeException(
                "Conformance hook \"{$key}\" did not prove the behaviour (call \$probe->pass() after exercising it).",
            );
        }
    }

    /** Check both outcomes so a policy that denies everyone cannot pass the probe. */
    public function assertPolicySuperAdminDecisions(): void
    {
        $callback = $this->callables['policySuperAdminDecisions'] ?? null;

        if (! is_callable($callback)) {
            throw new \RuntimeException(
                'Conformance hook "policySuperAdminDecisions" is required. Implement it in tests/Conformance/hooks.php or declare a divergence for this check.',
            );
        }

        $decisions = $callback();

        if (! is_array($decisions) || ($decisions['web'] ?? null) !== true) {
            throw new \RuntimeException('The policy probe must report a super-admin web actor allowed by the product policy.');
        }

        if (($decisions['api'] ?? null) !== false) {
            throw new \RuntimeException('The product policy granted super-admin authority to an API actor or the policy probe did not report a denial.');
        }
    }

    /**
     * The key of a users row created by the product's `fixtureUser` hook, for
     * products whose user model has no factory; null when there is no hook.
     * The hook returns the created model or its key.
     */
    public function fixtureUserKey(): int|string|null
    {
        $callback = $this->callables['fixtureUser'] ?? null;

        if (! is_callable($callback)) {
            return null;
        }

        $created = $callback();

        return $created instanceof \Illuminate\Database\Eloquent\Model ? $created->getKey() : $created;
    }

    public function hasCallable(string $key): bool
    {
        return is_callable($this->callables[$key] ?? null);
    }
}
