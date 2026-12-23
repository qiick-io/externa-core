<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use stdClass;

/**
 * Freezes the 1.6 ownerless-key root selection before typed grants are seeded.
 * The old key role is the reference. An eligible human must cover all of its
 * actions, fields, row filters and file access, or the first eligible human wins.
 */
final class ReleasedOwnerlessKeySelectorService
{
    public const string PROVENANCE = 'externa-1.6-ownerless-keys';

    public function __construct(
        private readonly ReleasedFallbackPermissionService $permissions,
        private readonly ReleasedOwnerlessCollectionFilterService $filters,
    ) {}

    public function pendingKeys(): Builder
    {
        return DB::table('api_keys')->whereNull('oauth_client_id')->whereNull('owner_id')
            ->whereNull('owner_principal_id')->whereNull('revoked_at')
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()));
    }

    public function usersInOrganisation(string $organisation): Builder
    {
        $users = DB::table('users')->whereNull('deleted_at')->where('is_active', true)->whereNotNull('email_verified_at');
        if (Schema::hasColumn('users', 'organisation_id')) {
            return $users->where('organisation_id', $organisation);
        }

        return $organisation === ReleasedAccessDefaults::ORGANISATION_ID ? $users : $users->whereIn('id', []);
    }

    public function importedServicePrincipal(string $organisation): ?stdClass
    {
        $principals = $this->activePrincipals($organisation)->where('type', 'service')
            ->where('metadata->provenance', self::PROVENANCE)->limit(2)->get();

        if ($principals->count() > 1) {
            throw new RuntimeException("Organisation {$organisation} already has more than one imported API key service principal.");
        }

        return $principals->first();
    }

    public function activePrincipals(string $organisation): Builder
    {
        return DB::table('principals')->where('organisation_id', $organisation)->whereNull('deactivated_at')
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isEligible(int $userId, string $organisation): bool
    {
        return $this->usersInOrganisation($organisation)->where('id', $userId)->exists()
            && array_intersect(['super-admin', 'admin'], $this->permissions->forMember($userId, $organisation)['roleNames']) !== [];
    }

    /**
     * The optional fixed root is used when replaying a partially completed import.
     *
     * @return array{rootUserId: ?int, losses: list<array<string, mixed>>}
     */
    public function select(string $organisation, bool $shouldReportLosses = false, ?int $fixedRootId = null): array
    {
        $keys = $this->pendingKeys()->where('organisation_id', $organisation)->lazyById(100);
        if ($keys->isEmpty()) {
            return ['rootUserId' => null, 'losses' => []];
        }

        $candidates = $this->usersInOrganisation($organisation)->orderBy('created_at')->orderBy('id');
        if ($fixedRootId !== null) {
            $candidates->where('id', $fixedRootId);
        }

        $fallbackUserId = null;
        $fallbackLosses = [];

        foreach ($candidates->lazy() as $candidate) {
            $authority = $this->permissions->forMember((int) $candidate->id, $organisation);
            if (array_intersect(['super-admin', 'admin'], $authority['roleNames']) === []) {
                continue;
            }

            $shouldCollectRows = $fallbackUserId === null && $shouldReportLosses;
            $losses = $this->losses($keys, $authority, $shouldCollectRows);
            if (! $losses->valid()) {
                return ['rootUserId' => (int) $candidate->id, 'losses' => []];
            }

            if ($fallbackUserId === null) {
                $fallbackUserId = (int) $candidate->id;
                if ($shouldReportLosses) {
                    $fallbackLosses = iterator_to_array($losses, false);
                }
            }
        }

        return ['rootUserId' => $fallbackUserId, 'losses' => $fallbackLosses];
    }

    /** @param iterable<stdClass> $keys @param array{isSuperAdmin: bool, roleIds: list<int>, permissionNames: list<string>} $authority */
    private function losses(iterable $keys, array $authority, bool $shouldCollectRows): Generator
    {
        // A valid instance super-admin covers every permission the key role has.
        if ($authority['isSuperAdmin']) {
            return;
        }

        $ownerBundles = array_map($this->collectionBundle(...), $authority['roleIds']);
        $hasCollectionGrants = array_any($ownerBundles, fn (array $bundle): bool => $bundle['matrix'] !== []);
        $ownerFiles = DB::table('file_permissions')->whereIn('role_id', $authority['roleIds'])->where('allowed', true)->pluck('action')->all();
        $canShowCollections = in_array('can-show-collections', $authority['permissionNames'], true);
        $canEditCollections = in_array('can-edit-collections', $authority['permissionNames'], true);

        foreach ($keys as $key) {
            $role = DB::table('roles')->where('id', $key->role_id)->value('name');
            if ($role === null || $role === 'super-admin') {
                continue;
            }

            yield from $this->collectionLosses($key, $ownerBundles, $hasCollectionGrants, $canShowCollections, $canEditCollections, $shouldCollectRows);
            yield from $this->fileLosses($key, $ownerFiles, $shouldCollectRows);
        }
    }

    /** @return array{matrix: array<int, array<string, bool>>, rules: array<int, array<string, mixed>>} */
    private function collectionBundle(int $roleId): array
    {
        $permissions = DB::table('collection_permissions')->where('role_id', $roleId)
            ->where('allowed', true)->get(['collection_id', 'action', 'rules']);
        $matrix = [];
        $rules = [];

        foreach ($permissions as $permission) {
            $collectionId = (int) $permission->collection_id;
            $matrix[$collectionId][(string) $permission->action] = true;
            $decoded = json_decode((string) $permission->rules, true);
            if (is_array($decoded) && empty($rules[$collectionId])) {
                $rules[$collectionId] = $decoded;
            }
        }

        return ['matrix' => $matrix, 'rules' => $rules];
    }

    /** @param array<string, mixed>|null $rules */
    private function normalize(?array $rules): array
    {
        return [
            'fields' => $this->filters->normalizeFields($rules),
            'item_filter' => $this->filters->normalizeItemFilter($rules['item_filter'] ?? null),
        ];
    }

    /** @param list<array{matrix: array<int, array<string, bool>>, rules: array<int, array<string, mixed>>}> $ownerBundles */
    private function collectionLosses(stdClass $key, array $ownerBundles, bool $hasCollectionGrants, bool $canShow, bool $canEdit, bool $shouldCollectRows): Generator
    {
        ['collection' => $actions, 'slugs' => $slugs] = self::scope($key);
        $keyBundle = $this->collectionBundle((int) $key->role_id);
        $permissions = DB::table('collection_permissions')->where('role_id', $key->role_id)->where('allowed', true)->lazyById(100);

        foreach ($permissions as $permission) {
            $action = $permission->action;
            if (! in_array($action, $actions, true)) {
                continue;
            }

            $collectionId = (int) $permission->collection_id;
            $collection = DB::table('collections')->where('id', $collectionId)->whereNull('deleted_at')->where('status', 'active')->first();
            if ($collection === null || ($slugs !== null && ! in_array(strtolower($collection->slug), $slugs, true))) {
                continue;
            }

            $previous = $this->normalize($keyBundle['rules'][$collectionId] ?? null);
            $ownerSets = [];
            $ownerAllows = ! $hasCollectionGrants && ($action === 'read' ? $canShow : $canEdit);
            foreach ($ownerBundles as $bundle) {
                if (isset($bundle['matrix'][$collectionId])) {
                    $ownerSets[] = $this->normalize($bundle['rules'][$collectionId] ?? null);
                    $ownerAllows = $ownerAllows || isset($bundle['matrix'][$collectionId][$action]);
                }
            }

            $ownerRules = ! $hasCollectionGrants && $canShow ? $this->normalize(null) : $this->filters->merge($ownerSets);
            $wasRemoved = ! $ownerAllows || $ownerRules === null;
            $proposed = $ownerRules === null ? null : $this->filters->intersect($previous, $ownerRules);
            $previousFilter = $previous['item_filter'];
            $proposedFilter = $proposed['item_filter'] ?? null;
            $fields = DB::table('collections_fields')->where('collection_id', $collectionId)->orderBy('sort_order')->get()->keyBy('name');
            $rowIds = $action === 'create' || ($wasRemoved && ! $shouldCollectRows) ? []
                : $this->lostCollectionRows($collectionId, $fields, $previousFilter, $proposedFilter, $wasRemoved, $shouldCollectRows);
            $lostFields = [];

            if (! $wasRemoved && $action !== 'delete') {
                foreach ($fields as $field) {
                    if (! $this->filters::hasNoData($field->type)
                        && ($previous['fields'] === [] || ($previous['fields'][$field->name][$action] ?? false))
                        && $proposed['fields'] !== [] && ! ($proposed['fields'][$field->name][$action] ?? false)) {
                        $lostFields[] = $field->name;
                    }
                }
                sort($lostFields);
            }

            $hasProspectiveRestriction = $action !== 'read' && $action !== 'delete' && $previousFilter !== $proposedFilter;
            if ($wasRemoved || $rowIds !== [] || $lostFields !== [] || $hasProspectiveRestriction) {
                yield ['keyPublicId' => $key->uuid, 'collectionSlug' => $collection->slug, 'resource' => 'collection-items',
                    'rowIds' => $rowIds, 'action' => $action, ...($wasRemoved ? ['actionLost' => true] : []),
                    ...($lostFields !== [] ? ['fields' => $lostFields] : []),
                    ...(! $wasRemoved && $hasProspectiveRestriction ? ['filter' => $proposedFilter] : [])];
            }
        }
    }

    /** @param Collection<string, stdClass> $fields @return list<int> */
    private function lostCollectionRows(int $collectionId, Collection $fields, ?array $previousFilter, ?array $proposedFilter, bool $wasRemoved, bool $shouldCollectRows): array
    {
        if (! $wasRemoved && $previousFilter === $proposedFilter) {
            return [];
        }

        $items = DB::table('collections_items')->where('collection_id', $collectionId)->whereNull('deleted_at')->select('id');
        $ids = [];

        foreach ($this->contentLocales() as $locale) {
            $previous = clone $items;
            $this->filters->constrain($previous, $fields, $previousFilter, $locale);
            if (! $wasRemoved) {
                $proposed = clone $items;
                $this->filters->constrain($proposed, $fields, $proposedFilter, $locale);
                $previous->whereNotIn('collections_items.id', $proposed);
            }

            if (! $shouldCollectRows) {
                $id = $previous->limit(1)->value('id');
                if ($id !== null) {
                    return [(int) $id];
                }
            } else {
                foreach ($previous->pluck('id') as $id) {
                    $ids[(int) $id] = true;
                }
            }
        }

        ksort($ids);

        return array_keys($ids);
    }

    /** @param list<string> $ownerFiles */
    private function fileLosses(stdClass $key, array $ownerFiles, bool $shouldCollectRows): Generator
    {
        $allowed = DB::table('file_permissions')->where('role_id', $key->role_id)->where('allowed', true)->pluck('action')->all();
        $scopes = self::scope($key)['files'];
        $actionGrants = array_intersect($scopes, $allowed);
        $previousPrivate = in_array('read_private', $actionGrants, true);
        $proposedPrivate = in_array('read_private', $ownerFiles, true);

        foreach (['create', 'read', 'read_private', 'update', 'delete'] as $action) {
            if (! in_array($action, $actionGrants, true)
                || ($action === 'read_private' && array_intersect(['read', 'update', 'delete'], $actionGrants) === [])) {
                continue;
            }

            $wasRemoved = ! in_array($action, $ownerFiles, true);
            $rowIds = [];
            if ($action !== 'create' && ($wasRemoved ? $shouldCollectRows : $previousPrivate && ! $proposedPrivate)) {
                $files = DB::table('files')->whereNull('deleted_at');
                if (is_string($key->organisation_id) && Schema::hasColumn('files', 'organisation_id')) {
                    $files->where('organisation_id', $key->organisation_id);
                }
                if ($action === 'read_private' || ! $wasRemoved) {
                    $files->where('effective_access', 'private');
                }

                foreach ($files->lazyById(250) as $file) {
                    $isPrivate = $this->isPrivateFile($file);
                    if ((! $isPrivate || in_array('read_private', $allowed, true)) && ($wasRemoved || ($isPrivate && ! $proposedPrivate))) {
                        $rowIds[] = (int) $file->id;
                        if (! $shouldCollectRows) {
                            break;
                        }
                    }
                }
            }

            if ($wasRemoved || $rowIds !== []) {
                yield ['keyPublicId' => $key->uuid, 'collectionSlug' => null, 'resource' => 'files', 'rowIds' => $rowIds,
                    'action' => $action, ...($wasRemoved ? ['actionLost' => true] : [])];
            }
        }
    }

    private function isPrivateFile(stdClass $file): bool
    {
        if (is_string($file->effective_access) && $file->effective_access !== '') {
            return $file->effective_access === 'private';
        }

        for ($depth = 0; $file !== null && $depth < 64; $depth++) {
            if ($file->access !== null) {
                return $file->access === 'private';
            }

            $file = $file->parent_id === null ? null : DB::table('files')->whereNull('deleted_at')->where('id', $file->parent_id)->first();
        }

        return false;
    }

    /** @return array{collection: list<string>, files: list<string>, slugs: list<string>|null} */
    public static function scope(stdClass $credential): array
    {
        $scopes = json_decode((string) $credential->scopes, true);
        $known = ['collections:read', 'collections:write', 'files:read', 'files:write', 'mcp:read', 'mcp:write'];
        if (! is_array($scopes) || ! array_is_list($scopes) || array_any($scopes, fn (mixed $scope): bool => ! in_array($scope, $known, true))) {
            $scopes = [];
        }

        $slugs = ReleasedCredentialSnapshot::storedCollectionSlugs($credential->collection_slugs);
        $collection = in_array('collections:write', $scopes, true) ? ['create', 'read', 'update', 'delete']
            : (in_array('collections:read', $scopes, true) ? ['read'] : []);
        $files = in_array('files:write', $scopes, true) ? ['read', 'read_private', 'create', 'update', 'delete']
            : (in_array('files:read', $scopes, true) ? ['read', 'read_private'] : []);

        return ['collection' => $collection, 'files' => $files,
            'slugs' => $slugs === null ? null : array_values(array_filter(array_map(fn (mixed $slug): string => strtolower(trim((string) $slug)), $slugs)))];
    }

    /** @return list<string> */
    private function contentLocales(): array
    {
        $defaults = config('collections.locales', ['en', 'it']);
        if (! is_array($defaults)) {
            $defaults = ['en', 'it'];
        }

        $defaults = array_values(array_filter($defaults, fn (mixed $locale): bool => is_string($locale) && $locale !== ''));
        $settings = DB::table('settings')->where('scope', 'project')->where('scope_ref', '')
            ->where('group', 'project')->where('key', 'content_locales')->value('value');
        $locales = $settings === null ? config('settings.project.defaults.content_locales') : json_decode((string) $settings, true);

        if (! is_array($locales)) {
            return $defaults !== [] ? $defaults : ['en'];
        }

        $valid = [];
        $catalog = require __DIR__.'/released-content-locale-codes.php';
        foreach ($locales as $locale) {
            if (is_string($locale) && trim($locale) !== '' && (in_array(trim($locale), $catalog, true) || in_array(trim($locale), $defaults, true))) {
                $valid[] = trim($locale);
            }
        }

        return $valid === [] ? ($defaults !== [] ? $defaults : ['en']) : array_values(array_unique($valid));
    }
}
