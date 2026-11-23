<?php

declare(strict_types=1);

// Endpoint names map to src/endpoints/{name}.php. Only names in this list are
// ever included, so no part of the request reaches the include path.
const ROUTES = ['list', 'rename', 'move', 'delete'];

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

    return ($count === 1 && in_array($name, ROUTES, true)) ? $name : null;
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

    // Every endpoint is a Worker-signed JSON POST; nothing below runs unsigned.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        sendError('Method not allowed.', 405);
    }

    $declaredLength = $_SERVER['CONTENT_LENGTH'] ?? '';

    if ((is_numeric($declaredLength) && (int) $declaredLength > MAX_JSON_BODY) || strlen(requestBody()) > MAX_JSON_BODY) {
        sendError('Request body too large.', 413);
    }

    $valid = isRequestSignatureValid(
        (string) configValue('worker_secret'),
        '/' . $name,
        is_string($_SERVER['HTTP_X_TIMESTAMP'] ?? null) ? $_SERVER['HTTP_X_TIMESTAMP'] : '',
        is_string($_SERVER['HTTP_X_SIGNATURE'] ?? null) ? $_SERVER['HTTP_X_SIGNATURE'] : '',
        requestBody(),
        time()
    );

    if (!$valid) {
        sendError('Unauthorized.', 401);
    }

    require __DIR__ . '/endpoints/' . $name . '.php';
}
