<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';

/**
 * API Test: API key authentication and its configuration
 * Tests: the API key gate in src/router.php via /list/
 */

const AUTH_SERVER_PORT = 8001;

echo "Testing API key authentication...\n";

$body = '{"path":""}';
$key = (string) (require __DIR__ . '/config.php')['api_key'];

// Test 1: The configured key is accepted, with the scheme in any case
echo "  - Accept the API key... ";
foreach (['Bearer', 'bearer', 'BEARER'] as $scheme) {
    $headers = ['Authorization' => "{$scheme} {$key}"] + ApiTestHelpers::authHeaders();
    ApiTestHelpers::assertSuccess(ApiTestHelpers::request('POST', '/list/', $body, $headers), "Scheme '{$scheme}' accepted");
}
echo "OK\n";

// Test 2: Missing, malformed, or wrong keys are rejected alike
echo "  - Reject bad credentials... ";
$cases = [
    'no Authorization header' => ['Content-Type' => 'application/json'],
    'wrong key' => ApiTestHelpers::authHeaders(str_repeat('x', 40)),
    'key prefix' => ApiTestHelpers::authHeaders(substr($key, 0, -1)),
    'key with a suffix' => ApiTestHelpers::authHeaders($key . 'x'),
    'key in another case' => ApiTestHelpers::authHeaders(strtoupper($key)),
    'Basic scheme' => ['Authorization' => 'Basic ' . base64_encode("user:{$key}")] + ApiTestHelpers::authHeaders(),
    'no scheme' => ['Authorization' => $key] + ApiTestHelpers::authHeaders(),
    'two spaces' => ['Authorization' => "Bearer  {$key}"] + ApiTestHelpers::authHeaders(),
    'empty token' => ['Authorization' => 'Bearer '] + ApiTestHelpers::authHeaders(),
    'trailing text' => ['Authorization' => "Bearer {$key} x"] + ApiTestHelpers::authHeaders(),
    'key in X-Api-Key' => ['X-Api-Key' => $key, 'Content-Type' => 'application/json'],
];
foreach ($cases as $label => $headers) {
    $response = ApiTestHelpers::request('POST', '/list/', $body, $headers);
    ApiTestHelpers::assertError($response, 401, "Rejected: {$label}");
    ApiTestHelpers::assertEquals('Unauthorized.', $response['json']['message'] ?? null, "Generic message: {$label}");
}
echo "OK\n";

// Test 3: A JSON media type with parameters is accepted
echo "  - Accept application/json with a charset... ";
$headers = ['Content-Type' => 'application/json; charset=utf-8'] + ApiTestHelpers::authHeaders();
$response = ApiTestHelpers::request('POST', '/list/', $body, $headers);
ApiTestHelpers::assertSuccess($response, 'Charset parameter accepted');
echo "OK\n";

// Test 4: Only JSON objects are parsed
echo "  - Reject bodies that are not JSON objects... ";
$bodies = [
    'invalid JSON' => ['{"path":', 'application/json'],
    'JSON array' => ['[""]', 'application/json'],
    'JSON string' => ['"x"', 'application/json'],
    'form encoding' => ['path=', 'application/x-www-form-urlencoded'],
];
foreach ($bodies as $label => [$raw, $type]) {
    $headers = ['Content-Type' => $type] + ApiTestHelpers::authHeaders();
    $response = ApiTestHelpers::request('POST', '/list/', $raw, $headers);
    ApiTestHelpers::assertError($response, 400, "Rejected: {$label}");
}
echo "OK\n";

// Test 5: Oversized bodies are refused, but only after the key is checked
echo "  - Reject an oversized body... ";
$big = '{"path":"","pad":"' . str_repeat('a', 65536) . '"}';
$response = ApiTestHelpers::request('POST', '/list/', $big, ApiTestHelpers::authHeaders());
ApiTestHelpers::assertError($response, 413, 'Oversized body rejected');
$response = ApiTestHelpers::request('POST', '/list/', $big, ['Content-Type' => 'application/json']);
ApiTestHelpers::assertError($response, 401, 'Oversized body without a key rejected as unauthorized');
echo "OK\n";

// Test 6: No CORS; JSON responses carry the security headers
echo "  - Send security headers and no CORS headers... ";
$response = ApiTestHelpers::apiPost('/list/', ['path' => '']);
$headers = array_change_key_case($response['headers'], CASE_LOWER);
ApiTestHelpers::assertTrue(!isset($headers['access-control-allow-origin']), 'No CORS header');
ApiTestHelpers::assertEquals('nosniff', $headers['x-content-type-options'] ?? null, 'nosniff header');
ApiTestHelpers::assertEquals('no-store', $headers['cache-control'] ?? null, 'no-store header');
ApiTestHelpers::assertEquals(
    "default-src 'none'; frame-ancestors 'none'",
    $headers['content-security-policy'] ?? null,
    'CSP header'
);
$response = ApiTestHelpers::request('OPTIONS', '/list/');
ApiTestHelpers::assertError($response, 405, 'OPTIONS is not answered as a CORS preflight');
echo "OK\n";

// Test 7: Error responses carry the security headers too
echo "  - Send security headers on error responses... ";
$raw = 'not json';
$errorResponses = [
    '401 no key' => ApiTestHelpers::request('POST', '/list/', $body, ['Content-Type' => 'application/json']),
    '400 bad body' => ApiTestHelpers::request('POST', '/list/', $raw, ApiTestHelpers::authHeaders()),
    '404 unknown route' => ApiTestHelpers::request('POST', '/nope/', $body, ApiTestHelpers::authHeaders()),
    '405 wrong method' => ApiTestHelpers::request('GET', '/list/'),
    '413 oversized' => ApiTestHelpers::request('POST', '/list/', $big, ApiTestHelpers::authHeaders()),
];
foreach ($errorResponses as $label => $response) {
    $headers = array_change_key_case($response['headers'], CASE_LOWER);
    ApiTestHelpers::assertEquals('nosniff', $headers['x-content-type-options'] ?? null, "nosniff on {$label}");
    ApiTestHelpers::assertEquals('no-store', $headers['cache-control'] ?? null, "no-store on {$label}");
    ApiTestHelpers::assertEquals(
        "default-src 'none'; frame-ancestors 'none'",
        $headers['content-security-policy'] ?? null,
        "CSP on {$label}"
    );
}
ApiTestHelpers::assertEquals('POST', $errorResponses['405 wrong method']['headers']['Allow'] ?? null, 'Allow header on 405');
echo "OK\n";

// Test 8: A missing or unusable API key fails closed
echo "  - Fail closed on invalid API key configuration... ";
$keyConfigs = [
    'api_key missing' => [],
    'api_key empty' => ['api_key' => ''],
    'api_key too short' => ['api_key' => str_repeat('k', 31)],
    'api_key with a space' => ['api_key' => str_repeat('k', 32) . ' x'],
    'api_key not a string' => ['api_key' => 12345678901234567890],
];
foreach ($keyConfigs as $label => $config) {
    $file = ApiTestHelpers::createTempFile('<?php return ' . var_export($config, true) . ';', 'php');
    $pid = startTestServer(AUTH_SERVER_PORT, 'APP_CONFIG=' . escapeshellarg($file));

    try {
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . AUTH_SERVER_PORT);
        $sent = is_string($config['api_key'] ?? null) && $config['api_key'] !== '' ? $config['api_key'] : $key;
        $response = ApiTestHelpers::apiPost('/list/', ['path' => ''], $sent);
        ApiTestHelpers::assertError($response, 500, "Rejected: {$label}");
        ApiTestHelpers::assertEquals('Server configuration error.', $response['json']['message'] ?? null, "Generic message: {$label}");
    } finally {
        stopTestServer($pid);
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . SERVER_PORT);
    }
}
echo "OK\n";

echo "All API key tests passed!\n";
