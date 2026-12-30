<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Initial super admin (explicit CreateSuperAdminSeeder)
    |--------------------------------------------------------------------------
    |
    | The explicitly invoked seeder requires a password. Outside `local` and
    | `testing`, it must also meet the instance password policy (#821).
    | Normal installation creates the first owner through the setup link.
    |
    */

    'first_name' => env('INITIAL_SUPER_ADMIN_FIRST_NAME', 'Super'),
    'last_name' => env('INITIAL_SUPER_ADMIN_LAST_NAME', 'Admin'),
    'email' => env('INITIAL_SUPER_ADMIN_EMAIL', 'superadmin@example.com'),
    'password' => env('INITIAL_SUPER_ADMIN_PASSWORD'),
];
