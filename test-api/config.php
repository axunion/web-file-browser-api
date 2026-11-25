<?php

declare(strict_types=1);

// Configuration the API test server loads through APP_CONFIG, so tests use
// their own storage (test-api/storage/) and never a developer's config.php.
return [
    // Test-only value; never use it anywhere else.
    'api_key'       => 'test-api-key-0123456789abcdefghijkl',
    'upload_origin' => 'https://app.example.test',
];
