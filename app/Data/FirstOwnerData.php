<?php

declare(strict_types=1);

namespace App\Data;

/** Validated organisation and account details entered during first-run setup. */
final readonly class FirstOwnerData
{
    public function __construct(
        public string $organisationName,
        public string $firstName,
        public ?string $lastName,
        public string $email,
        #[\SensitiveParameter] public string $password,
    ) {}
}
