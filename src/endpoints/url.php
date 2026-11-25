<?php

declare(strict_types=1);

// Issues a signed URL for GET /file or POST /upload. The URL is relative to the
// API base URL, so it stays correct behind a proxy or under a subdirectory.
try {
    $input = jsonBody();
    $endpoint = jsonInput('endpoint');

    if ($endpoint !== 'file' && $endpoint !== 'upload') {
        throw new ValidationException("Parameter 'endpoint' must be 'file' or 'upload'.");
    }

    [$method, $maxTtl] = ROUTES[$endpoint];
    $path = jsonInput('path');

    // Canonical lines are joined with "\n", and /file and /upload reject such URLs.
    if (preg_match('/[\x00-\x1F]/', $path) === 1) {
        throw new ValidationException('Path must not contain control characters.');
    }

    // Resolving rejects traversal now; the target itself is checked on use.
    if ($endpoint === 'file') {
        resolvePathWithTrash($path);
    } else {
        resolvePath($path);
    }

    // A present null is invalid, as in jsonInput(), never the default.
    $ttl = array_key_exists('expires_in', $input) ? $input['expires_in'] : ($endpoint === 'file' ? 3600 : $maxTtl);

    if (!is_int($ttl) || $ttl < 1 || $ttl > $maxTtl) {
        throw new ValidationException("Parameter 'expires_in' must be an integer from 1 to {$maxTtl}.");
    }

    $exp = (string) (time() + $ttl);
    $fields = ['path' => $path, 'exp' => $exp];

    if ($endpoint === 'upload') {
        $max = array_key_exists('max_size', $input) ? $input['max_size'] : Config::UPLOAD_MAX_SIZE;

        if (!is_int($max) || $max < 1 || $max > Config::UPLOAD_MAX_SIZE) {
            throw new ValidationException(
                "Parameter 'max_size' must be an integer from 1 to " . Config::UPLOAD_MAX_SIZE . '.'
            );
        }

        $types = array_key_exists('types', $input) ? $input['types'] : [];

        if (
            !is_array($types) || !array_is_list($types)
            || array_filter($types, fn(mixed $type): bool => !is_string($type)) !== []
            || array_diff($types, Config::UPLOAD_ALLOWED_TYPES) !== []
        ) {
            throw new ValidationException("Parameter 'types' must be a list of allowed MIME types.");
        }

        $fields += ['max' => (string) $max, 'types' => implode(',', array_unique($types))];
    } elseif (array_key_exists('max_size', $input) || array_key_exists('types', $input)) {
        throw new ValidationException("Parameters 'max_size' and 'types' apply only to 'upload'.");
    }

    $signature = urlSignature(urlSecret(), [$method, '/' . $endpoint, ...array_values($fields)]);

    sendSuccess([
        'method'     => $method,
        'url'        => $endpoint . '?' . http_build_query($fields + ['sig' => $signature], '', '&', PHP_QUERY_RFC3986),
        'expires_at' => (int) $exp,
    ]);
} catch (Throwable $e) {
    handleError($e);
}
