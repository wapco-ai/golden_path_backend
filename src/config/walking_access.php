<?php

return [
    // Zero disables offline door access. Scheduled doors always require live data.
    'offline_seconds' => (int) env('WALKING_OFFLINE_SECONDS', 10800),
    'live_only_doors' => array_filter(explode(',', (string) env('WALKING_LIVE_ONLY_DOORS', ''))),
];
