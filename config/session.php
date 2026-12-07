<?php

declare(strict_types=1);

return [
    'driver' => env('SESSION_DRIVER', 'file'),
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'files' => storage_path('sessions'),
    'connection' => env('SESSION_CONNECTION'),
];
