<?php

return [
    'deployment' => env('AYDRA_REFERENCE_CACHE_DEPLOYMENT'),
    'validated' => (bool) env('AYDRA_REFERENCE_CACHE_VALIDATED', false),
    'direct_reads' => (bool) env('AYDRA_REFERENCE_CACHE_DIRECT_READS', false),
];
