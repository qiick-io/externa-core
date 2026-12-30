<?php

declare(strict_types=1);

namespace App\Data;

/**
 * An account's effective authority at one point in an access change.
 *
 * @phpstan-type CollectionRules array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}
 */
final readonly class EffectiveDelegatedAccessData
{
    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $unscopedActions
     * @param  array<int, array<string, bool>>  $collectionActions
     * @param  array<int, array<string, CollectionRules>>  $collectionRules  by collection and action
     * @param  list<string>  $fileActions
     */
    public function __construct(
        public string $organisation,
        public bool $isSuperAdmin,
        public array $permissions,
        public array $unscopedActions,
        public array $collectionActions,
        public array $collectionRules,
        public array $fileActions,
    ) {}
}
