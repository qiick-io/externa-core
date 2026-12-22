<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;

return [
    'permission_enum' => PermissionEnum::class,
    'web_guards' => ['web'],
    'api_guards' => [],
    'step_up' => ['enabled' => true],
    'migrations' => [
        'groups' => false,
    ],
    'principals' => [
        'organisation_required' => true,
        'types' => ['user', 'service', 'agent', 'ceiling', 'public-api'],
    ],
];
