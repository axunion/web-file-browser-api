<?php

declare(strict_types=1);

/**
 * Bootstrap file for Web File Browser API
 *
 * Loads all required classes and provides helper functions for endpoints.
 */

// Load all core classes in dependency order
require_once __DIR__ . '/Exceptions.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/PathSecurity.php';
require_once __DIR__ . '/DirectoryScanner.php';
require_once __DIR__ . '/FileOperations.php';
require_once __DIR__ . '/UploadValidator.php';
require_once __DIR__ . '/FileDownload.php';

const MIN_SECRET_LENGTH = 32;

// Settings come from APP_DIR/config.php (APP_DIR is the parent of src/). Under
// the built-in test server only, the APP_CONFIG environment variable names
// another file, so API tests use their own storage; on a real server it is
// ignored, since the file it names would be executed.
function configValue(string $key): ?string
{
    static $config = null;

    if ($config === null) {
        $envFile = PHP_SAPI === 'cli-server' ? getenv('APP_CONFIG') : false;
        $file = ($envFile !== false && $envFile !== '') ? $envFile : dirname(__DIR__) . '/config.php';
        $loaded = is_file($file) ? require $file : [];
        $config = is_array($loaded) ? $loaded : [];
    }

    $value = $config[$key] ?? null;

    return is_string($value) && $value !== '' ? $value : null;
}

// Storage directories are never searched for or created: each must exist and be
// writable, and no two may be the same or nested, so none is reachable through
// another. A violation is a deployment error, reported without revealing paths.
if (!defined('TESTING_MODE')) {
    $storage = [];

    foreach (['data_dir', 'trash_dir', 'nonce_dir'] as $key) {
        $path = configValue($key);
        $real = $path === null ? false : realpath($path);

        if ($real === false || !is_dir($real) || !is_writable($real)) {
            error_log("API configuration error: {$key} is missing, not a directory, or not writable.");
            sendError('Server configuration error.', 500);
        }

        $real = rtrim($real, '/\\') . DIRECTORY_SEPARATOR;

        foreach ($storage as $other) {
            if (str_starts_with($real, $other) || str_starts_with($other, $real)) {
                error_log('API configuration error: data_dir, trash_dir, and nonce_dir must be distinct and not nested.');
                sendError('Server configuration error.', 500);
            }
        }

        $storage[$key] = $real;
    }

    define('API_DATA_DIR', rtrim($storage['data_dir'], '/\\'));
    define('API_TRASH_DIR', rtrim($storage['trash_dir'], '/\\'));
    define('API_NONCE_DIR', rtrim($storage['nonce_dir'], '/\\'));

    // The one origin allowed to read /upload responses (scheme://host[:port]).
    $uploadOrigin = configValue('upload_origin');

    if ($uploadOrigin === null || preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?\z#', $uploadOrigin) !== 1) {
        error_log('API configuration error: upload_origin must be an origin such as https://app.example.com.');
        sendError('Server configuration error.', 500);
    }

    // Both secrets are required even before they are all in use, and must
    // differ so that a leaked URL key cannot forge management requests.
    $workerSecret = configValue('worker_secret');
    $urlSecret = configValue('url_secret');

    if (
        $workerSecret === null || $urlSecret === null
        || strlen($workerSecret) < MIN_SECRET_LENGTH || strlen($urlSecret) < MIN_SECRET_LENGTH
        || hash_equals($workerSecret, $urlSecret)
    ) {
        error_log('API configuration error: worker_secret and url_secret must be distinct and at least '
            . MIN_SECRET_LENGTH . ' characters.');
        sendError('Server configuration error.', 500);
    }
}

const SIGNATURE_MAX_SKEW = 300;

/**
 * Check a Worker request signature (docs/architecture.md, "Request signing").
 * Every input is part of the HMAC, so none of them can be altered; the result
 * deliberately doesn't say which check failed.
 */
function isRequestSignatureValid(
    string $secret,
    string $path,
    string $timestamp,
    string $signature,
    string $body,
    int $now
): bool {
    if (preg_match('/^[0-9]{1,12}\z/', $timestamp) !== 1 || preg_match('/^[0-9a-f]{64}\z/', $signature) !== 1) {
        return false;
    }

    if (abs($now - (int) $timestamp) > SIGNATURE_MAX_SKEW) {
        return false;
    }

    $canonical = "POST\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $body);

    return hash_equals(hash_hmac('sha256', $canonical, $secret), $signature);
}

/**
 * Check a browser-facing signed URL (docs/architecture.md, "Signed URLs").
 * $lines is the canonical string's lines in order (method, path, then each
 * signed query value); $exp, one of those values, must lie in
 * (now, now + $maxTtl]. The result doesn't say which check failed.
 *
 * @param list<string> $lines
 */
function isSignedUrlValid(string $secret, array $lines, string $exp, string $signature, int $maxTtl, int $now): bool
{
    if (preg_match('/^[0-9]{1,12}\z/', $exp) !== 1 || preg_match('/^[0-9a-f]{64}\z/', $signature) !== 1) {
        return false;
    }

    if ((int) $exp <= $now || (int) $exp > $now + $maxTtl) {
        return false;
    }

    return hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret), $signature);
}

// Path resolution (data directory only)
function resolvePath(string $userPath): string
{
    return PathSecurity::resolveSafePath(API_DATA_DIR, $userPath);
}

// Path resolution with trash directory support
// If path starts with "trash/", resolves to trash directory
function resolvePathWithTrash(string $userPath): string
{
    $segments = explode('/', trim($userPath, '/'));

    if ($segments[0] === 'trash') {
        return PathSecurity::resolveSafePath(API_TRASH_DIR, implode('/', array_slice($segments, 1)));
    }

    return resolvePath($userPath);
}

const MAX_JSON_BODY = 65536;

// The raw request body, read once (at most MAX_JSON_BODY + 1 bytes, so the
// caller can tell an oversized body apart). Signature checks and JSON parsing
// must both see these exact bytes.
function requestBody(): string
{
    static $body = null;

    if ($body === null) {
        $read = file_get_contents('php://input', false, null, 0, MAX_JSON_BODY + 1);
        $body = $read === false ? '' : $read;
    }

    return $body;
}

// A string parameter from the JSON object body of a management request. An
// absent key reads as ''; any present non-string value, null included, is a 400.
function jsonInput(string $key): string
{
    static $input = null;

    if ($input === null) {
        $contentType = is_string($_SERVER['CONTENT_TYPE'] ?? null) ? $_SERVER['CONTENT_TYPE'] : '';

        if (preg_match('#^application/json\s*(;|$)#i', $contentType) !== 1) {
            throw new ValidationException('Content-Type must be application/json.');
        }

        try {
            $decoded = json_decode(requestBody(), false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ValidationException('Request body is not valid JSON.');
        }

        if (!$decoded instanceof stdClass) {
            throw new ValidationException('Request body must be a JSON object.');
        }

        $input = get_object_vars($decoded);
    }

    if (!array_key_exists($key, $input)) {
        return '';
    }

    $value = $input[$key];

    if (!is_string($value)) {
        throw new ValidationException("Invalid value for parameter '{$key}'.");
    }

    return $value;
}

// A string parameter from the query string of a signed URL. An absent key reads
// as '' and an array value (`path[]=`) throws; a repeated key keeps its last
// value, which is also the one the signature was checked against.
function queryInput(string $key): string
{
    static $query = null;

    if ($query === null) {
        $raw = is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '';
        parse_str($raw, $query);
    }

    if (!array_key_exists($key, $query)) {
        return '';
    }

    $value = $query[$key];

    if (!is_string($value)) {
        throw new ValidationException("Invalid value for parameter '{$key}'.");
    }

    return $value;
}

// JSON response helpers
/**
 * @param array<string, mixed> $data
 */
function sendSuccess(array $data = [], int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    echo json_encode(
        array_merge(['status' => 'success'], $data),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function sendError(string $message, int $code = 400): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    echo json_encode(
        ['status' => 'error', 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

// Exception handler
function handleError(Throwable $e): void
{
    error_log('API error: ' . $e->getMessage());

    if ($e instanceof FileTooLargeException) {
        sendError($e->getMessage(), 413);
    }

    // User input errors (400 Bad Request)
    if ($e instanceof PathException || $e instanceof ValidationException) {
        sendError($e->getMessage(), 400);
    }

    if ($e instanceof DirectoryException) {
        sendError('The requested directory operation could not be completed.', 400);
    }

    // Runtime/business logic errors (400 Bad Request)
    if ($e instanceof RuntimeException) {
        sendError('The requested operation could not be completed.', 400);
    }

    // Unexpected errors (500 Internal Server Error)
    sendError('An unexpected error occurred.', 500);
}
