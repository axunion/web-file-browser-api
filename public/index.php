<?php

declare(strict_types=1);

// The only PHP entry point. The document root is APP_DIR/public, so the
// application code is always one level up.

// Errors go to the log only: a failing require or realpath() would otherwise
// print filesystem paths into the response on hosts with display_errors on.
ini_set('display_errors', '0');

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/router.php';

dispatchRequest();
