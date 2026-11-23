<?php

declare(strict_types=1);

// Copy to config.php in APP_DIR (beside src/) and adjust. config.php is never
// committed or deployed; place it on the server by hand.
return [
    'data_dir'      => __DIR__ . '/storage/data',
    'trash_dir'     => __DIR__ . '/storage/trash',
    'nonce_dir'     => __DIR__ . '/storage/nonces',
    // The app's origin, the only one allowed to read /upload responses.
    'upload_origin' => 'https://app.example.com',
    // Two distinct secrets of at least 32 characters, shared with the Worker,
    // e.g. bin2hex(random_bytes(32)) each. Until both are set, every request
    // fails with 500.
    'worker_secret' => '', // signs Worker -> API requests
    'url_secret'    => '', // signs browser-facing URLs
];
