<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';

/**
 * API Test: Front controller routing and storage configuration
 */

const LAYOUT_SERVER_PORT = 8002;

echo "Testing front controller and storage configuration...\n";

// Test 1: Trailing slash is optional
echo "  - Route without trailing slash... ";
$response = ApiTestHelpers::signedPost('/list', ['path' => '']);
ApiTestHelpers::assertSuccess($response, 'Endpoint reachable without trailing slash');
echo "OK\n";

// Test 2: Unknown paths and files beside the front controller are 404 JSON
echo "  - Reject paths that are not endpoints... ";
foreach (['/', '/nope', '/list/extra', '/index.php', '/app-path.php', '/data/directory/.gitkeep', '/src/bootstrap.php'] as $path) {
    $response = ApiTestHelpers::request('POST', $path);
    ApiTestHelpers::assertError($response, 404, "Not an endpoint ({$path})");
}
echo "OK\n";

// Test 3: Invalid storage configuration fails closed without revealing paths
echo "  - Fail closed on invalid storage configuration... ";
$goodData = __DIR__ . '/storage/data';
$goodTrash = __DIR__ . '/storage/trash';
$goodNonces = __DIR__ . '/storage/nonces';
$validStorage = "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodTrash}', 'nonce_dir' => '{$goodNonces}']";
$badConfigs = [
    'both directories missing' => "['data_dir' => '/nonexistent-data-dir', 'trash_dir' => '/nonexistent-trash-dir']",
    'trash directory missing' => "['data_dir' => '{$goodData}', 'trash_dir' => '/nonexistent-trash-dir']",
    'data directory is a file' => "['data_dir' => __FILE__, 'trash_dir' => '{$goodData}']",
    'keys absent' => '[]',
    'config is not an array' => "'nonexistent'",
    'same directory twice' => "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodData}']",
    'trash inside data' => "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodData}/directory']",
    'data inside trash' => "['data_dir' => '{$goodData}/directory', 'trash_dir' => '{$goodData}']",
    'nonce directory missing' => "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodTrash}', 'nonce_dir' => '/nonexistent-nonce-dir']",
    'nonce directory inside data' => "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodTrash}', 'nonce_dir' => '{$goodData}/directory']",
    'nonce directory is trash' => "['data_dir' => '{$goodData}', 'trash_dir' => '{$goodTrash}', 'nonce_dir' => '{$goodTrash}']",
    'upload_origin missing' => $validStorage,
    'upload_origin with a path' => substr($validStorage, 0, -1) . ", 'upload_origin' => 'https://app.example.test/x']",
    'upload_origin wildcard' => substr($validStorage, 0, -1) . ", 'upload_origin' => '*']",
    'upload_origin with CRLF' => substr($validStorage, 0, -1) . ", 'upload_origin' => \"https://a.test\\r\\nX-Injected: 1\"]",
];

foreach ($badConfigs as $label => $expr) {
    $badConfig = ApiTestHelpers::createTempFile("<?php return {$expr};", 'php');
    $pid = startTestServer(LAYOUT_SERVER_PORT, 'APP_CONFIG=' . escapeshellarg($badConfig));

    try {
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . LAYOUT_SERVER_PORT);
        $response = ApiTestHelpers::signedPost('/list/', ['path' => '']);
        ApiTestHelpers::assertError($response, 500, "Rejected: {$label}");
        ApiTestHelpers::assertTrue(
            !str_contains($response['body'], 'nonexistent') && !str_contains($response['body'], 'storage'),
            "Error does not reveal the configured path ({$label})"
        );
    } finally {
        stopTestServer($pid);
    }
}
echo "OK\n";

echo "All layout tests passed!\n";
