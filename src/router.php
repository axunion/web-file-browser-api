<?php

declare(strict_types=1);

// Endpoint names map to src/endpoints/{name}.php. Only names in this list are
// ever included, so no part of the request reaches the include path. Each name
// maps to how it is authenticated: a JSON POST carrying the API key, or a signed
// URL with its method, maximum lifetime in seconds, and signed query fields in
// canonical order (docs/architecture.md, "Signed URLs").
const ROUTES = [
    'list'   => 'key',
    'rename' => 'key',
    'move'   => 'key',
    'delete' => 'key',
    'url'    => 'key',
    'file'   => ['GET', 86400, ['path', 'exp']],
    'upload' => ['POST', 900, ['path', 'exp', 'max', 'types']],
];

/**
 * Resolve the endpoint name for a request, relative to the directory the front
 * controller is served from. A trailing slash is optional.
 */
function routeName(string $requestUri, string $scriptName): ?string
{
    $path = parse_url($requestUri, PHP_URL_PATH);

    if (!is_string($path)) {
        return null;
    }

    $base = rtrim(dirname($scriptName), '/\\');

    if ($base !== '') {
        if (!str_starts_with($path, $base . '/')) {
            return null;
        }

        $path = substr($path, strlen($base));
    }

    $name = preg_replace('#^/([a-z-]+)/?$#', '$1', $path, -1, $count);

    return ($count === 1 && is_string($name) && array_key_exists($name, ROUTES)) ? $name : null;
}

function dispatchRequest(): void
{
    $name = routeName(
        is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '',
        is_string($_SERVER['SCRIPT_NAME'] ?? null) ? $_SERVER['SCRIPT_NAME'] : ''
    );

    if ($name === null) {
        sendError('Not found.', 404);
    }

    $route = ROUTES[$name];

    if ($route === 'key') {
        requireApiKey();
    } else {
        requireSignedUrl($name, ...$route);
    }

    require __DIR__ . '/endpoints/' . $name . '.php';
}

// Nothing below runs without the API key: a management request must be a JSON
// POST of at most MAX_JSON_BODY bytes with `Authorization: Bearer <api_key>`.
function requireApiKey(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        sendError('Method not allowed.', 405);
    }

    // Apache under CGI/FastCGI passes the header only through the rewrite in
    // public/.htaccess, which exposes it as REDIRECT_HTTP_AUTHORIZATION.
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    if (!is_string($authorization) || !isApiKeyValid((string) configValue('api_key'), $authorization)) {
        sendError('Unauthorized.', 401);
    }

    $declaredLength = $_SERVER['CONTENT_LENGTH'] ?? '';

    if ((is_numeric($declaredLength) && (int) $declaredLength > MAX_JSON_BODY) || strlen(requestBody()) > MAX_JSON_BODY) {
        sendError('Request body too large.', 413);
    }
}

/**
 * A signed URL must use its method and carry a valid, unexpired signature over
 * its fields. When upload_origin is set, /upload responses, errors included,
 * carry that origin's CORS header so the app can read them; nothing else does.
 *
 * @param non-empty-string $method
 * @param list<string> $fields
 */
function requireSignedUrl(string $name, string $method, int $maxTtl, array $fields): void
{
    $uploadOrigin = configValue('upload_origin');

    if ($name === 'upload' && $uploadOrigin !== null) {
        header('Access-Control-Allow-Origin: ' . $uploadOrigin);
        header('Vary: Origin');
    }

    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        sendError('Method not allowed.', 405);
    }

    try {
        $values = array_map(queryInput(...), $fields);
        $exp = queryInput('exp');
        $signature = queryInput('sig');
    } catch (ValidationException) {
        sendError('Unauthorized.', 401);
    }

    // Canonical lines are joined with "\n", so a signed value may never contain a
    // control character: otherwise one field could spill into the next.
    foreach ($values as $value) {
        if (preg_match('/[\x00-\x1F]/', $value) === 1) {
            sendError('Unauthorized.', 401);
        }
    }

    $valid = isSignedUrlValid(
        urlSecret(),
        [$method, '/' . $name, ...$values],
        $exp,
        $signature,
        $maxTtl,
        time()
    );

    if (!$valid) {
        sendError('Unauthorized.', 401);
    }
}
