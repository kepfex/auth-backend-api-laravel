<?php

return [
    // Minutos adicionales después de la última ventana de marcación.
    'closure_margin_minutes' => env('ATTENDANCE_CLOSURE_MARGIN_MINUTES', 15),

    // disabled | preview | live. La fecha inicial limita la recuperación histórica.
    'scheduler_mode' => env('ATTENDANCE_SCHEDULER_MODE', 'disabled'),
    'scheduler_start' => env('ATTENDANCE_SCHEDULER_START'),
    'catch_up_days' => env('ATTENDANCE_CATCH_UP_DAYS', 2),
];
