<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;

return [
    'permission_enum' => PermissionEnum::class,
    'web_guards' => ['web'],
    'api_guards' => [],
    'migrations' => [
        'groups' => false,
    ],
    'resource_grants' => [
        'enabled' => (bool) env('EXTERNA_REHEARSAL_ENABLE_RESOURCE_GRANTS', false),
        'migrations' => true,
        'schedule' => false,
    ],
    'principals' => [
        'organisation_required' => true,
        'types' => ['user', 'service', 'agent', 'ceiling', 'public-api'],
    ],
];
