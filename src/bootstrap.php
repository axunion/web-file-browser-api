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

// Storage directories are never searched for or created: each must exist, and
// the two must be distinct and not nested, so neither is reachable through the
// other. A violation is a deployment error, reported without revealing paths.
if (!defined('TESTING_MODE')) {
    $storage = [];

    foreach (['data_dir', 'trash_dir'] as $key) {
        $path = configValue($key);
        $real = $path === null ? false : realpath($path);
        $storage[$key] = ($real !== false && is_dir($real)) ? rtrim($real, '/\\') . DIRECTORY_SEPARATOR : null;
    }

    [$dataDir, $trashDir] = [$storage['data_dir'], $storage['trash_dir']];

    if (
        $dataDir === null || $trashDir === null
        || str_starts_with($dataDir, $trashDir) || str_starts_with($trashDir, $dataDir)
    ) {
        error_log('API configuration error: data_dir and trash_dir must be distinct, non-nested directories.');
        sendError('Server configuration error.', 500);
    }

    define('API_DATA_DIR', rtrim($dataDir, '/\\'));
    define('API_TRASH_DIR', rtrim($trashDir, '/\\'));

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
