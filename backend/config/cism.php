<?php

return [
    'lab_enabled' => filter_var(env('CISM_LAB_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
