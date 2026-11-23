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
}

// Constant-time API key comparison
function isApiKeyValid(string $configuredKey, ?string $providedKey): bool
{
    return $providedKey !== null && hash_equals($configuredKey, $providedKey);
}

// Require a valid X-Api-Key header when a key is configured.
// The API_KEY environment variable (used by tests/CI) takes precedence over
// config.php; an empty env value falls through to the config file.
// No configured key means authentication is disabled.
function requireApiKey(): void
{
    $envKey = getenv('API_KEY');
    $configured = ($envKey !== false && $envKey !== '') ? $envKey : configValue('api_key');

    if ($configured === null) {
        return;
    }

    $provided = $_SERVER['HTTP_X_API_KEY'] ?? null;

    if (!is_string($provided) || !isApiKeyValid($configured, $provided)) {
        sendError('Invalid or missing API key.', 401);
    }
}

// CORS handling (skip in test mode)
function handleCors(): void
{
    if (!Config::ENABLE_CORS) {
        return;
    }

    $origin = configValue('cors_allowed_origin') ?? Config::CORS_ALLOWED_ORIGIN;

    header('Access-Control-Allow-Origin: ' . $origin);
    if ($origin !== '*') {
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: ' . Config::CORS_ALLOWED_METHODS);
    header('Access-Control-Allow-Headers: ' . Config::CORS_ALLOWED_HEADERS);
    header('Access-Control-Max-Age: ' . Config::CORS_MAX_AGE);

    // Handle preflight OPTIONS request
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// HTTP method validation
/**
 * @param list<string> $allowedMethods
 */
function validateMethod(array $allowedMethods): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], $allowedMethods, true)) {
        header('Allow: ' . implode(', ', $allowedMethods));
        sendError('Method not allowed.', 405);
    }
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

// Safe input retrieval
/**
 * @param INPUT_GET|INPUT_POST $type
 */
function getInput(int $type, string $key, string $default = ''): string
{
    $value = filter_input($type, $key, FILTER_UNSAFE_RAW);

    // filter_input() returns false for non-scalar values (e.g. array parameters)
    if ($value === false) {
        throw new ValidationException("Invalid value for parameter '{$key}'.");
    }

    return $value ?? $default;
}

// JSON response helpers
/**
 * @param array<string, mixed> $data
 */
function sendSuccess(array $data = [], int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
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

// Initialize CORS handling and authentication (skip in test mode).
// Order matters: handleCors() exits early for OPTIONS, keeping CORS
// preflight requests unauthenticated.
if (!defined('TESTING_MODE')) {
    handleCors();
    requireApiKey();
}
