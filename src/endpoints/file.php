<?php

declare(strict_types=1);

// The router has already verified the signed URL (path and exp).
try {
    $path = queryInput('path');
    $target = resolvePathWithTrash($path);

    // Dot-names (e.g. the .seq_lock files) are never served.
    PathSecurity::validateFileName(basename($target));

    // resolvePathWithTrash() canonicalizes only the parent, so resolve the
    // final component too: a symlink must not lead outside storage, nor to a
    // dot-name inside it.
    $real = realpath($target);
    $inStorage = $real !== false && (
        str_starts_with($real, API_DATA_DIR . DIRECTORY_SEPARATOR)
        || str_starts_with($real, API_TRASH_DIR . DIRECTORY_SEPARATOR)
    );

    if (!$inStorage || !is_file($real)) {
        sendError('File not found.', 404);
    }

    PathSecurity::validateFileName(basename($real));

    FileDownload::send($real, (int) queryInput('exp'), time());
} catch (Throwable $e) {
    handleError($e);
}
