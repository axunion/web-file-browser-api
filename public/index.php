<?php

declare(strict_types=1);

// The only PHP entry point. app-path.php returns the location of APP_DIR
// relative to this file; deploy generates it, and the committed copy points at
// the repository root.

// Errors go to the log only: a failing require or realpath() would otherwise
// print filesystem paths into the response on hosts with display_errors on.
ini_set('display_errors', '0');

$appPath = require __DIR__ . '/app-path.php';

if (!is_string($appPath) || $appPath === '') {
    http_response_code(500);
    exit;
}

require __DIR__ . '/' . $appPath . '/src/bootstrap.php';
require __DIR__ . '/' . $appPath . '/src/router.php';

dispatchRequest();
