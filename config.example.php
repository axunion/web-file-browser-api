<?php

declare(strict_types=1);

// Copy to config.php in APP_DIR (beside src/) and adjust. config.php is never
// committed or deployed; place it on the server by hand.
return [
    'data_dir'            => __DIR__ . '/storage/data',
    'trash_dir'           => __DIR__ . '/storage/trash',
    // Uncomment and set a long random value (e.g. bin2hex(random_bytes(32))).
    // Never deploy this placeholder: it is public in the repository.
    // 'api_key'          => '',
    'cors_allowed_origin' => 'https://example.com', // default: '*'
];
