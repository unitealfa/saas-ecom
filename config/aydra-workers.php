<?php

return [
    'driver' => env('AYDRA_LOCAL_WORKERS', 'off'),
    'redis_connections' => ['default', 'cache', 'sessions', 'queues', 'locks', 'permissions', 'rate_limiter', 'catalogs', 'horizon_meta'],
];
