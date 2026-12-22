<?php

return [
    'sessions' => [
        // Solo credenciales móviles con una instalación identificada.
        'idle_days' => env('GUARDIAN_SESSION_IDLE_DAYS', 90),
        'max_days' => env('GUARDIAN_SESSION_MAX_DAYS', 365),
    ],
];
