<?php

declare(strict_types=1);

// Copy to config.php in APP_DIR (beside src/) and adjust. config.php is never
// committed or deployed; place it on the server by hand. Files are stored in
// storage/ beside it, created on first use.
return [
    // Required: at least 32 printable ASCII characters without spaces, e.g.
    // bin2hex(random_bytes(32)). Callers send it as `Authorization: Bearer <api_key>`.
    // Until it is set, every request fails with 500.
    'api_key'       => '',
    // Optional: the browser origin allowed to read /upload responses.
    'upload_origin' => 'https://app.example.com',
];
