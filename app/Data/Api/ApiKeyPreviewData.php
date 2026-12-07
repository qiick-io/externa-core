<?php

declare(strict_types=1);

namespace App\Data\Api;

/** The proposed role, resource selection and owner for a new key. */
final readonly class ApiKeyPreviewData
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $collections
     */
    public function __construct(public int $roleId, public int $ownerId, public array $scopes, public ?array $collections) {}
}
