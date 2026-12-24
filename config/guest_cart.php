<?php

return [
    // Sliding inactivity expiration in minutes.
    'ttl_minutes' => (int) env('GUEST_CART_TTL_MINUTES', 1440),
];
