<?php

return [
    // Training endpoints (SQLi/IDOR/race fixtures) are OFF unless explicitly enabled.
    'training_enabled' => (bool) env('LAB_ENABLED', false),

    // Seeded demo accounts. No built-in default: seeding is skipped in production when unset.
    'demo_password' => env('DEMO_PASSWORD'),
    'lab_password' => env('LAB_ACCOUNT_PASSWORD'),

    // Failed-login lockout (per email + IP).
    'login_max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
    'login_decay_seconds' => (int) env('LOGIN_DECAY_SECONDS', 900),
];
