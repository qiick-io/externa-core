<?php

declare(strict_types=1);

namespace App\Data;

/**
 * Credentials used by the first-owner wizard and the explicit admin seeder.
 */
readonly class InitialSuperAdminData
{
    public function __construct(
        public string $firstName,
        public ?string $lastName,
        public string $email,
        #[\SensitiveParameter] public string $password,
    ) {}
}
