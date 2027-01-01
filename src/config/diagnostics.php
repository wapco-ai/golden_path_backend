<?php

return [
    'enabled' => env('TRIP_DIAGNOSTICS', false) === true,
    'revision' => env('DIAGNOSTICS_REVISION', 'unknown'),
    'days' => max(1, min(14, (int) env('DIAGNOSTICS_DAYS', 14))),
    // Internal account ID => unique random UUID per enrollment. Rotate after withdrawal.
    'testers' => json_decode(env('DIAGNOSTICS_TESTERS', '{}'), true) ?: [],
    'operators' => explode(',', env('DIAGNOSTICS_OPERATORS', '')),
];
