<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';
require_once __DIR__ . '/../src/Config.php';

/**
 * API Test: Issuing signed URLs
 * Tests: /url/
 */

const DATA_DIR = __DIR__ . '/storage/data';
const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

echo "Testing signed URL issuing...\n";

$dir = DATA_DIR . '/url-test';
@mkdir($dir);
file_put_contents($dir . '/notes.txt', 'hello');
$png = ApiTestHelpers::createTempFile(base64_decode(PNG_1X1), 'png');
$pdf = ApiTestHelpers::createTempFile("%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n", 'pdf');

/**
 * @param array<string, mixed> $payload
 * @return array{code: int, headers: array<string, string|list<string>>, body: string, json: mixed}
 */
$issue = fn(array $payload): array => ApiTestHelpers::apiPost('/url/', $payload);

try {
    // Test 1: A download URL serves the file and expires in an hour by default
    echo "  - Issue a download URL... ";
    $before = time();
    $response = $issue(['endpoint' => 'file', 'path' => 'url-test/notes.txt']);
    ApiTestHelpers::assertSuccess($response, 'Download URL issued');
    $json = is_array($response['json']) ? $response['json'] : [];
    ApiTestHelpers::assertEquals('GET', $json['method'] ?? null, 'Method to use');
    ApiTestHelpers::assertTrue(str_starts_with((string) ($json['url'] ?? ''), 'file?'), 'URL is relative to the API base');
    $expiresAt = is_int($json['expires_at'] ?? null) ? $json['expires_at'] : 0;
    ApiTestHelpers::assertTrue($expiresAt >= $before + 3600 && $expiresAt <= time() + 3600, 'Default lifetime of one hour');
    $download = ApiTestHelpers::request('GET', '/' . $json['url']);
    ApiTestHelpers::assertEquals(200, $download['code'], 'Issued URL downloads');
    ApiTestHelpers::assertEquals('hello', $download['body'], 'Issued URL serves the file');
    echo "OK\n";

    // Test 2: Lifetime is set by expires_in, within the endpoint's limit
    echo "  - Honor expires_in... ";
    $response = $issue(['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => 86400]);
    ApiTestHelpers::assertSuccess($response, 'Maximum download lifetime accepted');
    $response = $issue(['endpoint' => 'upload', 'path' => 'url-test', 'expires_in' => 60]);
    ApiTestHelpers::assertSuccess($response, 'Short upload lifetime accepted');
    $json = is_array($response['json']) ? $response['json'] : [];
    ApiTestHelpers::assertTrue(($json['expires_at'] ?? 0) <= time() + 60, 'Upload lifetime applied');
    echo "OK\n";

    // Test 3: An upload URL stores a file within its limits
    echo "  - Issue an upload URL... ";
    $response = $issue(['endpoint' => 'upload', 'path' => 'url-test']);
    $json = is_array($response['json']) ? $response['json'] : [];
    ApiTestHelpers::assertEquals('POST', $json['method'] ?? null, 'Method to use');
    $stored = ApiTestHelpers::postFile('/' . $json['url'], $png, 'pixel.png');
    ApiTestHelpers::assertEquals('pixel.png', $stored['json']['filename'] ?? null, 'Issued URL uploads');
    ApiTestHelpers::assertTrue(is_file($dir . '/pixel.png'), 'File stored');

    $response = $issue(['endpoint' => 'upload', 'path' => 'url-test', 'max_size' => 10]);
    $json = is_array($response['json']) ? $response['json'] : [];
    ApiTestHelpers::assertError(ApiTestHelpers::postFile('/' . $json['url'], $png, 'big.png'), 413, 'max_size enforced');

    $response = $issue(['endpoint' => 'upload', 'path' => 'url-test', 'types' => ['image/png']]);
    $json = is_array($response['json']) ? $response['json'] : [];
    ApiTestHelpers::assertError(ApiTestHelpers::postFile('/' . $json['url'], $pdf, 'doc.pdf'), 400, 'types enforced');
    ApiTestHelpers::assertSuccess(ApiTestHelpers::postFile('/' . $json['url'], $png, 'typed.png'), 'Listed type accepted');
    echo "OK\n";

    // Test 4: Invalid requests are refused with 400
    echo "  - Reject invalid parameters... ";
    $invalid = [
        'endpoint missing' => ['path' => 'url-test/notes.txt'],
        'unknown endpoint' => ['endpoint' => 'list', 'path' => ''],
        'endpoint not a string' => ['endpoint' => ['file'], 'path' => 'url-test/notes.txt'],
        'traversal' => ['endpoint' => 'file', 'path' => '../config.php'],
        'trailing dot-dot' => ['endpoint' => 'upload', 'path' => 'url-test/..'],
        'control character' => ['endpoint' => 'file', 'path' => "url-test/notes.txt\n1"],
        'missing parent directory' => ['endpoint' => 'file', 'path' => 'nope/a.txt'],
        'expires_in zero' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => 0],
        'expires_in over 24 hours' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => 86401],
        'upload expires_in over 15 minutes' => ['endpoint' => 'upload', 'path' => 'url-test', 'expires_in' => 901],
        'expires_in as a string' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => '60'],
        'expires_in as a float' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => 1.5],
        'max_size zero' => ['endpoint' => 'upload', 'path' => 'url-test', 'max_size' => 0],
        'max_size over the server limit' => ['endpoint' => 'upload', 'path' => 'url-test', 'max_size' => Config::UPLOAD_MAX_SIZE + 1],
        'type not allowed by the server' => ['endpoint' => 'upload', 'path' => 'url-test', 'types' => ['text/html']],
        'types not a list' => ['endpoint' => 'upload', 'path' => 'url-test', 'types' => 'image/png'],
        'types as an object' => ['endpoint' => 'upload', 'path' => 'url-test', 'types' => ['a' => 'image/png']],
        'max_size on a download' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'max_size' => 10],
        'types on a download' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'types' => []],
        'expires_in null' => ['endpoint' => 'file', 'path' => 'url-test/notes.txt', 'expires_in' => null],
        'max_size null' => ['endpoint' => 'upload', 'path' => 'url-test', 'max_size' => null],
        'types null' => ['endpoint' => 'upload', 'path' => 'url-test', 'types' => null],
    ];
    foreach ($invalid as $label => $payload) {
        ApiTestHelpers::assertError($issue($payload), 400, "Rejected: {$label}");
    }
    echo "OK\n";

    // Test 5: Issuing needs the API key
    echo "  - Require the API key... ";
    $response = ApiTestHelpers::apiPost('/url/', ['endpoint' => 'file', 'path' => 'url-test/notes.txt'], str_repeat('x', 40));
    ApiTestHelpers::assertError($response, 401, 'Wrong key rejected');
    echo "OK\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

echo "All URL issuing tests passed!\n";
