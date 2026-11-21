<?php

return [
    'worker_base_url' => env('WORKER_BASE_URL', 'https://worker.zanburak.ir'),
    'token_ttl_minutes' => env('UPLOAD_TOKEN_TTL', 20),
    'signing_key' => env('UPLOAD_TOKEN_SECRET', env('APP_KEY')),
    // Course video raw uploads (static disk default). Encode outputs use VIDEO_DISK / storage_disk.
    'video_disk' => env('VIDEO_DISK', 'static'),
    'local_processor' => [
        'protocol' => env('LOCAL_PROCESSOR_PROTOCOL', 'zanburak-video'),
        'download_url' => env('LOCAL_PROCESSOR_DOWNLOAD_URL', 'https://dl.zanburak.ir/apps/ZanburakVideoProcessor-Setup.exe'),
        'task_ttl_minutes' => env('LOCAL_PROCESSOR_TASK_TTL', 180),
        'min_free_bytes' => env('LOCAL_PROCESSOR_MIN_FREE_BYTES', 25 * 1024 * 1024 * 1024),
    ],
];
