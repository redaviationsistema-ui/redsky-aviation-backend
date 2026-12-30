<?php

return [
    'enabled' => env('CHARTER_NOTIFICATIONS_ENABLED', false),
    'push_enabled' => env('CHARTER_PUSH_ENABLED', false),
    'max_attempts' => (int) env('CHARTER_NOTIFICATION_MAX_ATTEMPTS', 6),
    'backoff_seconds' => [60, 120, 300, 900, 1800],
    'processing_timeout_minutes' => 10,
];
