<?php

return [
    'bookings_enabled' => env('EMPTY_LEG_BOOKINGS_ENABLED', false),
    'hold_minutes' => (int) env('EMPTY_LEG_HOLD_MINUTES', 15),
    'max_active_holds_per_publication' => (int) env('EMPTY_LEG_MAX_ACTIVE_HOLDS', 2),
    'currencies' => ['MXN', 'USD'],
];
