<?php

return [
    'timezone' => 'Asia/Vientiane',
    'staff_auth' => env('FEEDBACK_STAFF_AUTH', 'disabled'),
    'customer_jwt_secret' => env('ES_JWT_SECRET'),
    'test_unlimited_popup' => env('FEEDBACK_TEST_UNLIMITED_POPUP', false),
    'customer_total_enabled' => env('FEEDBACK_USER_SERVICE_TOTAL_ENABLED', true),
    'customer_sync' => [
        'live_enabled' => env('FEEDBACK_USER_SERVICE_SYNC_ENABLED', false),
        'request_interval_ms' => env('FEEDBACK_USER_SERVICE_REQUEST_INTERVAL_MS', 1000),
        'max_passes' => env('FEEDBACK_USER_SERVICE_MAX_PASSES', 1),
        'environment' => env('FEEDBACK_CUSTOMER_SOURCE_ENVIRONMENT'),
        'user_environment' => env('USER_SERVICE_ENVIRONMENT'),
        'user_url' => env('USER_SERVICE_BASE_URL'),
        'user_token' => env('USER_SERVICE_READ_TOKEN'),
        'feedback_url' => env('FEEDBACK_SYNC_BASE_URL'),
        'cohort_token' => env('FEEDBACK_COHORT_TOKEN'),
    ],
    'local_admin' => [
        'email' => env('FEEDBACK_LOCAL_ADMIN_EMAIL'),
        'password' => env('FEEDBACK_LOCAL_ADMIN_PASSWORD'),
    ],
    'locale' => env('FEEDBACK_UI_LOCALE', 'lo'),
    'services' => [
        'app-backend' => ['token_hash' => env('FEEDBACK_APP_TOKEN_SHA256'), 'scopes' => ['config.read', 'response.write', 'response.read', 'invitation.write']],
        'user-adapter' => ['token_hash' => env('FEEDBACK_COHORT_TOKEN_SHA256'), 'scopes' => ['cohort.write']],
    ],
    'permissions' => ['analytics.read', 'feedback.read', 'customers.read', 'customer_identity.read', 'report.export', 'survey.read', 'survey.edit', 'rules.read', 'rules.edit', 'changes.read', 'changes.approve', 'changes.publish', 'audit.read', 'users.manage'],
];
