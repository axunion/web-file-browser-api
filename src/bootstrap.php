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
// another file, so API tests use their own config and storage; on a real
// server it is ignored, since the file it names would be executed.
function configFile(): string
{
    $envFile = PHP_SAPI === 'cli-server' ? getenv('APP_CONFIG') : false;

    return ($envFile !== false && $envFile !== '') ? $envFile : dirname(__DIR__) . '/config.php';
}

function configValue(string $key): ?string
{
    static $config = null;

    if ($config === null) {
        $loaded = is_file(configFile()) ? require configFile() : [];
        $config = is_array($loaded) ? $loaded : [];
    }

    $value = $config[$key] ?? null;

    return is_string($value) && $value !== '' ? $value : null;
}

// Every check below fails closed with a generic 500 that never reveals a path.
if (!defined('TESTING_MODE')) {
    $apiKey = configValue('api_key');

    // A Bearer token is printable ASCII without spaces; any other key could never match.
    if ($apiKey === null || strlen($apiKey) < MIN_SECRET_LENGTH || preg_match('/^[\x21-\x7E]+\z/', $apiKey) !== 1) {
        error_log('API configuration error: api_key must be at least ' . MIN_SECRET_LENGTH
            . ' printable ASCII characters without spaces.');
        sendError('Server configuration error.', 500);
    }

    // Optional: the one origin allowed to read /upload responses.
    $uploadOrigin = configValue('upload_origin');

    if ($uploadOrigin !== null && preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?\z#', $uploadOrigin) !== 1) {
        error_log('API configuration error: upload_origin must be an origin such as https://app.example.com.');
        sendError('Server configuration error.', 500);
    }

    // APP_DIR must sit above the document root (APP_DIR/public): if it were
    // inside it, Apache would serve config.php, src/, and stored files directly,
    // and run an uploaded file named x.php. Only this virtual host's root is
    // visible here, so storage/.htaccess below also denies direct access. An
    // empty DOCUMENT_ROOT would resolve to the working directory, so it fails too.
    $docRootValue = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $docRoot = is_string($docRootValue) && $docRootValue !== '' ? realpath($docRootValue) : false;
    $isServed = fn(string|false $path): bool => $path === false || $docRoot === false
        || str_starts_with($path . DIRECTORY_SEPARATOR, rtrim($docRoot, '/\\') . DIRECTORY_SEPARATOR);

    // Checked before storage is created, and again for where storage resolves to.
    if ($isServed(realpath(dirname(configFile())))) {
        error_log('API configuration error: the document root must be APP_DIR/public, with config.php outside it.');
        sendError('Server configuration error.', 500);
    }

    // Storage always lives in storage/ beside config.php, so no path is
    // configurable; missing directories are created on first use.
    foreach (['API_DATA_DIR' => 'data', 'API_TRASH_DIR' => 'trash'] as $constant => $name) {
        $dir = dirname(configFile()) . '/storage/' . $name;

        // Owner-only, since other accounts on a shared host may read 0755.
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $real = realpath($dir);

        if ($real === false || !is_dir($real) || !is_writable($real) || $isServed($real)) {
            error_log("API configuration error: storage/{$name} is not a writable directory outside the document root.");
            sendError('Server configuration error.', 500);
        }

        define($constant, $real);
    }

    // A symlink must not make one directory reachable through the other.
    if (
        str_starts_with(API_DATA_DIR . DIRECTORY_SEPARATOR, API_TRASH_DIR . DIRECTORY_SEPARATOR)
        || str_starts_with(API_TRASH_DIR . DIRECTORY_SEPARATOR, API_DATA_DIR . DIRECTORY_SEPARATOR)
    ) {
        error_log('API configuration error: storage/data and storage/trash must be distinct and not nested.');
        sendError('Server configuration error.', 500);
    }

    // Defense in depth for a host that also serves APP_DIR under another
    // document root: where that host honors .htaccess, Apache then refuses
    // every stored file instead of serving or running it. The API writes only
    // under storage/data and storage/trash, and refuses dot-names there, so no
    // nested .htaccess can re-grant access.
    $denyFile = dirname(configFile()) . '/storage/.htaccess';

    if (!is_file($denyFile) && @file_put_contents($denyFile, "Require all denied\n") === false) {
        error_log('API configuration error: cannot write storage/.htaccess.');
        sendError('Server configuration error.', 500);
    }
}

// Signed URLs are both issued (POST /url) and verified here, so their key never
// leaves the server; it is derived from api_key, and rotating api_key revokes
// every outstanding URL.
function urlSecret(): string
{
    return hash_hmac('sha256', 'signed-url', (string) configValue('api_key'));
}

/**
 * The signature of a signed URL: $lines is the canonical string's lines in
 * order (method, path, then each signed query value).
 *
 * @param list<string> $lines
 */
function urlSignature(string $secret, array $lines): string
{
    return hash_hmac('sha256', implode("\n", $lines), $secret);
}

/**
 * Check a signed URL (docs/architecture.md, "Signed URLs"). $exp, one of the
 * signed values, must lie in (now, now + $maxTtl]. The result doesn't say
 * which check failed.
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

    return hash_equals(urlSignature($secret, $lines), $signature);
}

/**
 * Check an Authorization header against the configured API key. Only the
 * Bearer scheme (case-insensitive, RFC 9110) is accepted, and the comparison
 * takes constant time.
 */
function isApiKeyValid(string $apiKey, string $authorization): bool
{
    if (preg_match('/^Bearer ([\x21-\x7E]+)\z/i', $authorization, $m) !== 1) {
        return false;
    }

    return hash_equals($apiKey, $m[1]);
}

// Path resolution (data directory only)
function resolvePath(string $userPath): string
{
    return PathSecurity::resolveSafePath(API_DATA_DIR, $userPath);
}

// Path resolution with trash directory support: a ".trash/" prefix resolves to
// the trash directory. validateFileName() refuses dot-names, so no item in the
// data directory can ever share that first segment.
function resolvePathWithTrash(string $userPath): string
{
    $segments = explode('/', trim($userPath, '/'));

    if ($segments[0] === '.trash') {
        return PathSecurity::resolveSafePath(API_TRASH_DIR, implode('/', array_slice($segments, 1)));
    }

    return resolvePath($userPath);
}

const MAX_JSON_BODY = 65536;

// The raw request body, read once (at most MAX_JSON_BODY + 1 bytes, so the
// caller can tell an oversized body apart).
function requestBody(): string
{
    static $body = null;

    if ($body === null) {
        $read = file_get_contents('php://input', false, null, 0, MAX_JSON_BODY + 1);
        $body = $read === false ? '' : $read;
    }

    return $body;
}

/**
 * The JSON object body of a management request, decoded once. Endpoints read
 * string parameters through jsonInput(); POST /url also takes numbers and lists.
 *
 * @return array<string, mixed>
 */
function jsonBody(): array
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

    return $input;
}

// A string parameter from the JSON body. An absent key reads as ''; any present
// non-string value, null included, is a 400.
function jsonInput(string $key): string
{
    $input = jsonBody();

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
