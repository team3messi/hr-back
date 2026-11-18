<?php

use App\Providers\AppServiceProvider;
use HR\Shared\Infrastructure\Providers\SharedServiceProvider;

return [
    AppServiceProvider::class,

    // Hexagonal modules: each module's provider binds its Ports to Adapters and registers its routes.
    SharedServiceProvider::class,
];
