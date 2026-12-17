<?php

return [
    // I-19: the deliberately vulnerable-by-design training endpoints are only
    // registered when this is true. Off unless a deployment turns it on.
    'training_enabled' => (bool) env('CISM_TRAINING_ENABLED', false),

    // I-12: failed logins allowed per account per minute, whatever the source IP.
    'login_attempts_per_account' => (int) env('CISM_LOGIN_ATTEMPTS', 5),
];
