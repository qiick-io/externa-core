<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\IdentityConfirmationServiceProvider;
use App\Providers\McpOAuthServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    IdentityConfirmationServiceProvider::class,
    McpOAuthServiceProvider::class,
];
