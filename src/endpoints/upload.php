<?php

declare(strict_types=1);

// The router has already verified the signed URL (path, exp, nonce, max, types).
try {
    $nonce = queryInput('nonce');
    $max = queryInput('max');
    $types = queryInput('types');

    if (preg_match('/^[0-9a-f]{32,128}\z/', $nonce) !== 1) {
        throw new ValidationException('Invalid upload nonce.');
    }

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

    // Checked before the nonce is claimed, so a request with no "file" field
    // (wrong name, or a body PHP dropped for exceeding post_max_size) leaves
    // the URL usable.
    $upload = $_FILES['file'] ?? null;

    if (
        !is_array($upload)
        || !is_string($upload['name'] ?? null) || !is_string($upload['tmp_name'] ?? null)
        || !is_int($upload['error'] ?? null) || !is_int($upload['size'] ?? null)
    ) {
        throw new ValidationException('Exactly one file is required in the "file" field.');
    }

    $now = time();
    $exp = (int) queryInput('exp');

    // Each claim holds its URL's exp and is removed only after that moment, by
    // this clock, so no URL can be used again. A claim without a readable exp
    // (still being written) is kept for twice the longest URL lifetime.
    foreach (glob(API_NONCE_DIR . DIRECTORY_SEPARATOR . '*') ?: [] as $old) {
        if (preg_match('/[0-9a-f]{64}\z/', $old) !== 1) {
            continue;
        }

        $claimedExp = @file_get_contents($old);
        $expired = is_string($claimedExp) && preg_match('/^[0-9]{1,12}\z/', $claimedExp) === 1
            ? (int) $claimedExp < $now
            : (int) @filemtime($old) < $now - 2 * ROUTES['upload'][1];

        if ($expired) {
            @unlink($old);
        }
    }

    // Claim the nonce atomically before accepting the file, so a URL works once.
    $claimPath = API_NONCE_DIR . DIRECTORY_SEPARATOR . hash('sha256', $nonce);
    $claim = @fopen($claimPath, 'x');

    if ($claim === false) {
        if (file_exists($claimPath)) {
            sendError('Unauthorized.', 401);
        }

        error_log('API configuration error: cannot create upload claims in nonce_dir.');
        sendError('Server configuration error.', 500);
    }

    fwrite($claim, (string) $exp);
    fclose($claim);

    // Cleanup removes a claim only after its exp, so a claim created after that
    // moment may be replacing a deleted one: refuse it and keep the claim.
    if (time() > $exp) {
        sendError('Unauthorized.', 401);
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
