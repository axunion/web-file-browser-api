<?php

declare(strict_types=1);

// Configuration the API test server loads through APP_CONFIG, so tests use
// their own storage and never a developer's config.php.
return [
    'data_dir'  => __DIR__ . '/storage/data',
    'trash_dir' => __DIR__ . '/storage/trash',
];
