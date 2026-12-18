<?php

use App\Providers\ApiRouteServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    ApiRouteServiceProvider::class,
];
