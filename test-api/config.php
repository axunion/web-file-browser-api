<?php

declare(strict_types=1);

// Configuration the API test server loads through APP_CONFIG, so tests use
// their own storage and never a developer's config.php.
return [
    'data_dir'  => __DIR__ . '/storage/data',
    'trash_dir' => __DIR__ . '/storage/trash',
    'nonce_dir' => __DIR__ . '/storage/nonces',
    'upload_origin' => 'https://app.example.test',
    // Test-only values; never use these anywhere else.
    'worker_secret' => 'test-worker-secret-0123456789abcdef',
    'url_secret'    => 'test-url-secret-0123456789abcdefgh',
];
