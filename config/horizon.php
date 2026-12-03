<?php

use App\Http\Middleware\Central\Auth\EnsureActiveCentralAccount;
use Illuminate\Support\Str;

$supervisor = [
    'connection' => 'redis',
    'balance' => false,
    'maxProcesses' => 1,
    'memory' => 128,
    'tries' => 3,
    'timeout' => 60,
];

return [
    'path' => 'horizon',
    'use' => 'horizon_meta',
    'prefix' => env('HORIZON_PREFIX', Str::slug((string) env('APP_NAME', 'aydra')).':local:horizon:'),
    'middleware' => ['web', 'auth:central', 'verified', EnsureActiveCentralAccount::class],
    'fast_termination' => false,
    'trim' => ['recent' => 60, 'pending' => 60, 'completed' => 60, 'recent_failed' => 1440, 'failed' => 1440, 'monitored' => 60],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'defaults' => [
        'account-mail' => [...$supervisor, 'queue' => ['default']],
        'documents' => [...$supervisor, 'queue' => ['saas-documents'], 'tries' => 1],
    ],
    'environments' => [
        'local' => ['account-mail' => [], 'documents' => []],
    ],
];
