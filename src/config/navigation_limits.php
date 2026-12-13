<?php

return [
    // Only list floors supported by the relevant map layer and database constraints.
    'guidance_floors' => [0, -1],
    'share_floors' => [0, -1],
    'guidance_image_max_kb' => (int) env('GUIDANCE_POINTS_IMAGE_MAX_KB', 5120),
];
