<?php

return [
    // This selects the intended financial context; APP_ENV is deliberately not used.
    'environment' => strtolower(trim((string) env('FINANCIAL_ENVIRONMENT', 'live'))),
    // Legacy isolated DEMO database identity settings; Empty Legs uses persisted row scope.
    'demo_database_name' => env('FINANCIAL_DEMO_DB_NAME'),
    'demo_database_host' => env('FINANCIAL_DEMO_DB_HOST'),
    'demo_database_server_address' => env('FINANCIAL_DEMO_DB_SERVER_ADDRESS'),
    'demo_database_username' => env('FINANCIAL_DEMO_DB_USERNAME'),
    'demo_isolation_marker' => env('FINANCIAL_DEMO_ISOLATION_MARKER'),
    'demo_system_admin_user_id' => (int) env('FINANCIAL_DEMO_SYSTEM_ADMIN_USER_ID', 0),
    'commercial_database_names' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('FINANCIAL_COMMERCIAL_DB_NAMES', env('FINANCIAL_PRODUCTION_DB_NAME', '')))
    ))),
    'charter_enabled' => (bool) env('FINANCIAL_CHARTER_ENABLED', true),
    'empty_legs_enabled' => (bool) env('FINANCIAL_EMPTY_LEGS_ENABLED', true),
    // The LIVE automation gate stays off unless an explicitly reviewed deployment enables it.
    'empty_leg_contract_auto_live_allowed' => (bool) env('FINANCIAL_EMPTY_LEG_CONTRACT_AUTO_LIVE_ALLOWED', false),
    // TEST auto-contracting remains opt-in at both deployment and admin policy levels.
    'empty_leg_contract_auto_test_allowed' => (bool) env('FINANCIAL_EMPTY_LEG_CONTRACT_AUTO_TEST_ALLOWED', false),
];
