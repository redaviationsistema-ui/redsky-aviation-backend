<?php

return [
    'bookings_enabled' => env('EMPTY_LEG_BOOKINGS_ENABLED', false),
    'payments_enabled' => env('EMPTY_LEG_PAYMENTS_ENABLED', false),
    'live_payments_enabled' => env('EMPTY_LEG_LIVE_PAYMENTS_ENABLED', false),
    'test_payments_enabled' => env('EMPTY_LEG_TEST_PAYMENTS_ENABLED', false),
    'test_auto_inventory_enabled' => env('EMPTY_LEG_TEST_AUTO_INVENTORY_ENABLED', false),
    'test_aircraft_templates' => [
        'synthetic-light-jet-v1' => [
            'model' => 'Synthetic TEST Light Jet v1',
            'category' => 'Light Jet',
            'capacity' => 8,
            'range_km' => 4500,
            'speed_kmh' => 700,
        ],
        'synthetic-turboprop-v1' => [
            'model' => 'Synthetic TEST Turboprop v1',
            'category' => 'Turboprop',
            'capacity' => 6,
            'range_km' => 1800,
            'speed_kmh' => 500,
        ],
    ],
    'notifications_enabled' => env('EMPTY_LEG_NOTIFICATIONS_ENABLED', false),
    'push_enabled' => env('EMPTY_LEG_PUSH_ENABLED', false),
    'email_enabled' => env('EMPTY_LEG_EMAIL_ENABLED', false),
    'notification_max_attempts' => (int) env('EMPTY_LEG_NOTIFICATION_MAX_ATTEMPTS', 6),
    'notification_reminders' => [
        'hold_minutes_before_expiry' => env('EMPTY_LEG_HOLD_REMINDER_MINUTES'),
        'balance_hours_before_due' => array_values(array_filter(array_map('intval', explode(',', (string) env('EMPTY_LEG_BALANCE_REMINDER_HOURS', ''))))),
        'flight_hours_before_departure' => array_values(array_filter(array_map('intval', explode(',', (string) env('EMPTY_LEG_FLIGHT_REMINDER_HOURS', ''))))),
    ],
    // No default: payment activation must wait for an approved settlement policy.
    'balance_due_days' => env('EMPTY_LEG_BALANCE_DUE_DAYS'),
    'stripe_maximum_minor' => 99_999_999,
    'stripe_minimum_minor' => ['MXN' => 1_000, 'USD' => 50],
    'hold_minutes' => (int) env('EMPTY_LEG_HOLD_MINUTES', 15),
    'max_active_holds_per_publication' => (int) env('EMPTY_LEG_MAX_ACTIVE_HOLDS', 2),
    'currencies' => ['MXN', 'USD'],
    'financial_admin_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS', ''))))),
];
