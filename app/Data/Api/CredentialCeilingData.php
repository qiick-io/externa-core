<?php

declare(strict_types=1);

namespace App\Data\Api;

/** The persisted role witness and allowed actions that determine a credential ceiling. */
final readonly class CredentialCeilingData
{
    /**
     * @param  list<string>  $collectionActions
     * @param  list<string>  $fileActions
     * @param  list<mixed>|null  $collectionSlugs
     */
    public function __construct(
        public string $keyPublicId,
        public string $rolePublicId,
        public array $collectionActions,
        public array $fileActions,
        public ?array $collectionSlugs,
    ) {}
}
