<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';

/**
 * API Test: Directory Listing Endpoint
 * Tests: /list/
 */

echo "Testing directory listing endpoint...\n";

// Test 1: List root directory
echo "  - List root directory... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => '']);
ApiTestHelpers::assertSuccess($response, 'Root directory listing');
ApiTestHelpers::assertArrayHasKey('list', $response['json'], 'Response has list key');
ApiTestHelpers::assertTrue(is_array($response['json']['list']), 'List is an array');
echo "OK\n";

// Test 2: List existing subdirectory
echo "  - List existing subdirectory... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => 'directory']);
ApiTestHelpers::assertSuccess($response, 'Subdirectory listing');
ApiTestHelpers::assertArrayHasKey('list', $response['json'], 'Response has list key');
echo "OK\n";

// Test 3: Invalid path (path traversal attempt)
echo "  - Reject path traversal attempt... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => '../../../etc']);
ApiTestHelpers::assertError($response, 400, 'Path traversal rejected');
foreach (['..', 'trash/..'] as $dotDotPath) {
    $response = ApiTestHelpers::signedPost('/list/', ['path' => $dotDotPath]);
    ApiTestHelpers::assertError($response, 400, "Trailing dot-dot rejected ({$dotDotPath})");
}
echo "OK\n";

// Test 4: Non-existent directory
echo "  - Handle non-existent directory... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => 'nonexistent-dir']);
ApiTestHelpers::assertError($response, 400, 'Non-existent directory');
echo "OK\n";

// Test 5: Verify response structure
echo "  - Verify response structure... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => '']);
ApiTestHelpers::assertSuccess($response);
if (!empty($response['json']['list'])) {
    $firstItem = $response['json']['list'][0];
    ApiTestHelpers::assertArrayHasKey('name', $firstItem, 'List item has name');
    ApiTestHelpers::assertArrayHasKey('type', $firstItem, 'List item has type');
    ApiTestHelpers::assertTrue(
        in_array($firstItem['type'], ['file', 'directory'], true),
        'Item type is file or directory'
    );
}
echo "OK\n";

// Test 6: Check content-type header
echo "  - Verify JSON content-type... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => '']);
$contentType = $response['headers']['Content-Type'] ?? '';
ApiTestHelpers::assertTrue(
    is_string($contentType) && str_contains($contentType, 'application/json'),
    'Content-Type is application/json'
);
echo "OK\n";

// Test 7: List trash directory via resolvePathWithTrash()
echo "  - List trash directory... ";
$trashDir = __DIR__ . '/storage/trash';
$trashTestFile = $trashDir . '/list-test-trash-item.txt';
file_put_contents($trashTestFile, 'trash content');
$response = ApiTestHelpers::signedPost('/list/', ['path' => 'trash']);
ApiTestHelpers::assertSuccess($response, 'Trash listing');
ApiTestHelpers::assertArrayHasKey('list', $response['json'], 'Trash response has list key');
@unlink($trashTestFile);
echo "OK\n";

// Test 8: Reject array path parameter with 400 (not 500)
echo "  - Reject array path parameter... ";
$response = ApiTestHelpers::signedPost('/list/', ['path' => ['x']]);
ApiTestHelpers::assertError($response, 400, 'Array path parameter rejected');
foreach ([null, 0, false] as $value) {
    $response = ApiTestHelpers::signedPost('/list/', ['path' => $value]);
    ApiTestHelpers::assertError($response, 400, 'Non-string path rejected (' . var_export($value, true) . ')');
}
echo "OK\n";

// Test 9: Reject GET method (every endpoint is a signed POST)
echo "  - Reject GET method... ";
$response = ApiTestHelpers::request('GET', '/list/?path=');
ApiTestHelpers::assertError($response, 405, 'GET method rejected on list endpoint');
echo "OK\n";

echo "All list endpoint tests passed!\n";
