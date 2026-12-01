<?php

return [
    'deployment' => env('AYDRA_REFERENCE_CACHE_DEPLOYMENT'),
    'backend' => env('AYDRA_REFERENCE_CACHE_BACKEND', 'file'),
    'validated' => (bool) env('AYDRA_REFERENCE_CACHE_VALIDATED', false),
    'direct_reads' => (bool) env('AYDRA_REFERENCE_CACHE_DIRECT_READS', false),
];
