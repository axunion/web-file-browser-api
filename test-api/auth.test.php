<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';

/**
 * API Test: Worker request signing and secret configuration
 * Tests: the signature gate in src/router.php via /list/
 */

const AUTH_SERVER_PORT = 8001;

echo "Testing Worker request signing...\n";

$body = '{"path":""}';

// Test 1: A correctly signed request succeeds
echo "  - Accept a correctly signed request... ";
$response = ApiTestHelpers::request('POST', '/list/', $body, ApiTestHelpers::signatureHeaders('/list/', $body));
ApiTestHelpers::assertSuccess($response, 'Signed request accepted');
echo "OK\n";

// Test 2: Missing, malformed, or mismatched signatures are rejected alike
echo "  - Reject bad signatures... ";
$valid = ApiTestHelpers::signatureHeaders('/list/', $body);
$cases = [
    'no signature headers' => ['Content-Type' => 'application/json'],
    'signature missing' => array_diff_key($valid, ['X-Signature' => true]),
    'timestamp missing' => array_diff_key($valid, ['X-Timestamp' => true]),
    'uppercase hex' => ['X-Signature' => strtoupper($valid['X-Signature'])] + $valid,
    'truncated signature' => ['X-Signature' => substr($valid['X-Signature'], 0, 63)] + $valid,
    'non-numeric timestamp' => ['X-Timestamp' => $valid['X-Timestamp'] . 'x'] + $valid,
    'wrong secret' => ApiTestHelpers::signatureHeaders('/list/', $body, null, str_repeat('x', 40)),
    'signed for another path' => ApiTestHelpers::signatureHeaders('/delete/', $body),
    'timestamp too old' => ApiTestHelpers::signatureHeaders('/list/', $body, time() - 301),
    'timestamp too far ahead' => ApiTestHelpers::signatureHeaders('/list/', $body, time() + 301),
];
foreach ($cases as $label => $headers) {
    $response = ApiTestHelpers::request('POST', '/list/', $body, $headers);
    ApiTestHelpers::assertError($response, 401, "Rejected: {$label}");
    ApiTestHelpers::assertEquals('Unauthorized.', $response['json']['message'] ?? null, "Generic message: {$label}");
}
echo "OK\n";

// Test 3: A body changed after signing is rejected
echo "  - Reject a tampered body... ";
$response = ApiTestHelpers::request('POST', '/list/', '{"path":"trash"}', $valid);
ApiTestHelpers::assertError($response, 401, 'Tampered body rejected');
echo "OK\n";

// Test 4: Timestamps within the window are accepted
echo "  - Accept timestamps inside the skew window... ";
foreach ([-299, 299] as $offset) {
    $response = ApiTestHelpers::signedPost('/list/', ['path' => ''], time() + $offset);
    ApiTestHelpers::assertSuccess($response, "Timestamp offset {$offset}s accepted");
}
echo "OK\n";

// Test 5: A JSON media type with parameters is accepted
echo "  - Accept application/json with a charset... ";
$headers = ['Content-Type' => 'application/json; charset=utf-8'] + ApiTestHelpers::signatureHeaders('/list/', $body);
$response = ApiTestHelpers::request('POST', '/list/', $body, $headers);
ApiTestHelpers::assertSuccess($response, 'Charset parameter accepted');
echo "OK\n";

// Test 5b: Only signed JSON objects are parsed
echo "  - Reject bodies that are not signed JSON objects... ";
$bodies = [
    'invalid JSON' => ['{"path":', 'application/json'],
    'JSON array' => ['[""]', 'application/json'],
    'JSON string' => ['"x"', 'application/json'],
    'form encoding' => ['path=', 'application/x-www-form-urlencoded'],
];
foreach ($bodies as $label => [$raw, $type]) {
    $headers = ['Content-Type' => $type] + ApiTestHelpers::signatureHeaders('/list/', $raw);
    $response = ApiTestHelpers::request('POST', '/list/', $raw, $headers);
    ApiTestHelpers::assertError($response, 400, "Rejected: {$label}");
}
echo "OK\n";

// Test 6: Oversized bodies are refused before any signature or JSON work
echo "  - Reject an oversized body... ";
$big = '{"path":"","pad":"' . str_repeat('a', 65536) . '"}';
$response = ApiTestHelpers::request('POST', '/list/', $big, ApiTestHelpers::signatureHeaders('/list/', $big));
ApiTestHelpers::assertError($response, 413, 'Oversized body rejected');
echo "OK\n";

// Test 7: No CORS; JSON responses carry the security headers
echo "  - Send security headers and no CORS headers... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => '']);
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

// Test 8: Error responses carry the security headers too
echo "  - Send security headers on error responses... ";
$raw = 'not json';
$errorResponses = [
    '401 unsigned' => ApiTestHelpers::request('POST', '/list/', $body, ['Content-Type' => 'application/json']),
    '400 bad body' => ApiTestHelpers::request('POST', '/list/', $raw, ['Content-Type' => 'application/json'] + ApiTestHelpers::signatureHeaders('/list/', $raw)),
    '404 unknown route' => ApiTestHelpers::request('POST', '/nope/', $body, ApiTestHelpers::signatureHeaders('/nope/', $body)),
    '405 wrong method' => ApiTestHelpers::request('GET', '/list/'),
    '413 oversized' => ApiTestHelpers::request('POST', '/list/', $big, ApiTestHelpers::signatureHeaders('/list/', $big)),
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

// Test 9: Missing, short, or identical secrets fail closed
echo "  - Fail closed on invalid secret configuration... ";
$data = __DIR__ . '/storage/data';
$trash = __DIR__ . '/storage/trash';
$good = str_repeat('w', 32);
$secretConfigs = [
    'worker_secret missing' => ['url_secret' => str_repeat('u', 32)],
    'url_secret missing' => ['worker_secret' => $good],
    'worker_secret too short' => ['worker_secret' => str_repeat('w', 31), 'url_secret' => str_repeat('u', 32)],
    'url_secret too short' => ['worker_secret' => $good, 'url_secret' => str_repeat('u', 31)],
    'secrets identical' => ['worker_secret' => $good, 'url_secret' => $good],
    'secret not a string' => ['worker_secret' => 12345, 'url_secret' => str_repeat('u', 32)],
];
foreach ($secretConfigs as $label => $secrets) {
    $config = [
        'data_dir' => $data,
        'trash_dir' => $trash,
        'nonce_dir' => __DIR__ . '/storage/nonces',
        'upload_origin' => 'https://app.example.test',
    ] + $secrets;
    $file = ApiTestHelpers::createTempFile('<?php return ' . var_export($config, true) . ';', 'php');
    $pid = startTestServer(AUTH_SERVER_PORT, 'APP_CONFIG=' . escapeshellarg($file));

    try {
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . AUTH_SERVER_PORT);
        $secret = is_string($secrets['worker_secret'] ?? null) ? $secrets['worker_secret'] : $good;
        $response = ApiTestHelpers::signedPost('/list/', ['path' => ''], null, $secret);
        ApiTestHelpers::assertError($response, 500, "Rejected: {$label}");
        ApiTestHelpers::assertEquals('Server configuration error.', $response['json']['message'] ?? null, "Generic message: {$label}");
    } finally {
        stopTestServer($pid);
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . SERVER_PORT);
    }
}
echo "OK\n";

echo "All request signing tests passed!\n";
