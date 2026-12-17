<?php

return [
    'demo_password' => env('CISM_DEMO_PASSWORD'),
    'training_password' => env('CISM_TRAINING_PASSWORD') ?: env('CISM_DEMO_PASSWORD'),
    'training_lab_enabled' => (bool) env('TRAINING_LAB_ENABLED', false),
    'token_cookie' => env('CISM_TOKEN_COOKIE', 'cism_token'),
    'cookie_secure' => (bool) env('CISM_COOKIE_SECURE', false),
];
