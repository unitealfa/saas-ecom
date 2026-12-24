<?php

return [
    // Visitor identification may last longer than a cart. Cart expiry comes from the shop.
    'visitor_retention_days' => (int) env('GUEST_CART_VISITOR_RETENTION_DAYS', 30),
];
