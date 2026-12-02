<?php

use App\Providers\AppServiceProvider;
use App\Providers\DatabaseSafetyServiceProvider;

return [
    // MUST stay first: it installs the connection guard (see DatabaseGuard)
    // before any other provider, session handler, cache store or queue can open
    // a database connection.
    DatabaseSafetyServiceProvider::class,
    AppServiceProvider::class,
];
