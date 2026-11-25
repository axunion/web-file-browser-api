<?php

declare(strict_types=1);

// The router has already verified the signed URL (path, exp, max, types). POST
// /url validates max and types before signing; they are checked again here so
// a URL can never exceed the server's limits.
try {
    $max = queryInput('max');
    $types = queryInput('types');

    if (preg_match('/^[1-9][0-9]{0,11}\z/', $max) !== 1 || (int) $max > Config::UPLOAD_MAX_SIZE) {
        throw new ValidationException('Invalid upload size limit.');
    }

    $allowedTypes = $types === '' ? Config::UPLOAD_ALLOWED_TYPES : explode(',', $types);

    if (array_diff($allowedTypes, Config::UPLOAD_ALLOWED_TYPES) !== []) {
        throw new ValidationException('Invalid upload types.');
    }

    // resolvePath() canonicalizes only the parent; resolve the directory itself
    // so a symlink cannot send the upload outside the data directory.
    $targetDir = realpath(resolvePath(queryInput('path')));

    if ($targetDir === false || ($targetDir !== API_DATA_DIR && !str_starts_with($targetDir, API_DATA_DIR . DIRECTORY_SEPARATOR))) {
        throw new ValidationException('Target path is not a directory in storage.');
    }

    $upload = $_FILES['file'] ?? null;

    if (
        !is_array($upload)
        || !is_string($upload['name'] ?? null) || !is_string($upload['tmp_name'] ?? null)
        || !is_int($upload['error'] ?? null) || !is_int($upload['size'] ?? null)
    ) {
        throw new ValidationException('Exactly one file is required in the "file" field.');
    }

    $file = [
        'name'     => $upload['name'],
        'type'     => is_string($upload['type'] ?? null) ? $upload['type'] : '',
        'tmp_name' => $upload['tmp_name'],
        'error'    => $upload['error'],
        'size'     => $upload['size'],
    ];

    $validator = new UploadValidator($allowedTypes, (int) $max);
    $validator->validate($file);
    $storedPath = $validator->uploadFile($targetDir, $file);

    sendSuccess(['filename' => basename($storedPath)]);
} catch (Throwable $e) {
    handleError($e);
}
