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
$response = ApiTestHelpers::apiPost('/list', ['path' => '']);
ApiTestHelpers::assertSuccess($response, 'Endpoint reachable without trailing slash');
echo "OK\n";

// Test 2: Unknown paths and files beside the front controller are 404 JSON
echo "  - Reject paths that are not endpoints... ";
foreach (['/', '/nope', '/list/extra', '/index.php', '/.htaccess', '/data/directory/.gitkeep', '/src/bootstrap.php'] as $path) {
    $response = ApiTestHelpers::request('POST', $path);
    ApiTestHelpers::assertError($response, 404, "Not an endpoint ({$path})");
}
echo "OK\n";

$key = (string) (require __DIR__ . '/config.php')['api_key'];

/**
 * Run $check against a server whose APP_CONFIG is config.php in a fresh
 * directory, after $prepare has set that directory up; the directory is
 * removed afterwards.
 *
 * @param array<string, mixed> $config
 * @param callable(string): void $prepare
 * @param callable(string): void $check
 */
$withAppDir = function (array $config, callable $prepare, callable $check): void {
    $appDir = sys_get_temp_dir() . '/api_layout_' . bin2hex(random_bytes(6));
    mkdir($appDir);
    file_put_contents($appDir . '/config.php', '<?php return ' . var_export($config, true) . ';');
    $prepare($appDir);
    $pid = startTestServer(LAYOUT_SERVER_PORT, 'APP_CONFIG=' . escapeshellarg($appDir . '/config.php'));

    try {
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . LAYOUT_SERVER_PORT);
        $check($appDir);
    } finally {
        stopTestServer($pid);
        ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . SERVER_PORT);
        exec('rm -rf ' . escapeshellarg($appDir));
    }
};

// Test 3: Storage beside config.php is created on first use
echo "  - Create storage beside config.php... ";
$withAppDir(['api_key' => $key], fn(string $dir) => null, function (string $dir): void {
    ApiTestHelpers::assertSuccess(ApiTestHelpers::apiPost('/list/', ['path' => '']), 'Request succeeds without storage/');
    ApiTestHelpers::assertTrue(is_dir($dir . '/storage/data') && is_dir($dir . '/storage/trash'), 'storage/data and storage/trash created');
    ApiTestHelpers::assertEquals(0700, fileperms($dir . '/storage/data') & 0777, 'storage/data is owner-only');
    ApiTestHelpers::assertEquals("Require all denied\n", @file_get_contents($dir . '/storage/.htaccess'), 'storage/.htaccess denies access');
});
echo "OK\n";

// Test 4: Unusable storage fails closed without revealing paths
echo "  - Fail closed on unusable storage... ";
$unusable = [
    'storage is a file' => fn(string $dir) => file_put_contents($dir . '/storage', 'x'),
    'storage/trash is a file' => function (string $dir): void {
        mkdir($dir . '/storage/data', 0755, true);
        file_put_contents($dir . '/storage/trash', 'x');
    },
    'storage/trash links to storage/data' => function (string $dir): void {
        mkdir($dir . '/storage/data', 0755, true);
        symlink($dir . '/storage/data', $dir . '/storage/trash');
    },
    'storage/data links into storage/trash' => function (string $dir): void {
        mkdir($dir . '/storage/trash/sub', 0755, true);
        symlink($dir . '/storage/trash/sub', $dir . '/storage/data');
    },
];
foreach ($unusable as $label => $prepare) {
    $withAppDir(['api_key' => $key], $prepare, function (string $dir) use ($label): void {
        $response = ApiTestHelpers::apiPost('/list/', ['path' => '']);
        ApiTestHelpers::assertError($response, 500, "Rejected: {$label}");
        ApiTestHelpers::assertEquals('Server configuration error.', $response['json']['message'] ?? null, "Generic message: {$label}");
        ApiTestHelpers::assertTrue(!str_contains($response['body'], $dir), "Error does not reveal the path ({$label})");
    });
}
echo "OK\n";

// Test 4b: config.php inside the document root fails closed, creating nothing
echo "  - Fail closed when config.php is inside the document root... ";
$inDocRoot = __DIR__ . '/../public/layout-test-' . bin2hex(random_bytes(6));
mkdir($inDocRoot);
file_put_contents($inDocRoot . '/config.php', '<?php return ' . var_export(['api_key' => $key], true) . ';');
$pid = startTestServer(LAYOUT_SERVER_PORT, 'APP_CONFIG=' . escapeshellarg($inDocRoot . '/config.php'));

try {
    ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . LAYOUT_SERVER_PORT);
    $response = ApiTestHelpers::apiPost('/list/', ['path' => '']);
    ApiTestHelpers::assertError($response, 500, 'Rejected: config.php inside the document root');
    ApiTestHelpers::assertTrue(!file_exists($inDocRoot . '/storage'), 'No storage created inside the document root');
} finally {
    stopTestServer($pid);
    ApiTestHelpers::setBaseUrl('http://' . SERVER_HOST . ':' . SERVER_PORT);
    exec('rm -rf ' . escapeshellarg($inDocRoot));
}

// Storage that resolves inside the document root fails closed too
$servedStorage = __DIR__ . '/../public/layout-test-' . bin2hex(random_bytes(6));
mkdir($servedStorage);

try {
    $withAppDir(['api_key' => $key], fn(string $dir) => symlink($servedStorage, $dir . '/storage'), function (string $dir): void {
        ApiTestHelpers::assertError(ApiTestHelpers::apiPost('/list/', ['path' => '']), 500, 'Rejected: storage linked into the document root');
    });
} finally {
    exec('rm -rf ' . escapeshellarg($servedStorage));
}
echo "OK\n";

// Test 5: upload_origin is optional, but must be an origin when set
echo "  - Validate upload_origin... ";
$withAppDir(['api_key' => $key], fn(string $dir) => null, function (string $dir): void {
    $png = ApiTestHelpers::createTempFile(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'png');
    $fields = ['path' => '', 'exp' => (string) (time() + 300), 'max' => '1048576', 'types' => ''];
    $good = ApiTestHelpers::postFile(ApiTestHelpers::signedUrl('POST', 'upload', $fields), $png, 'a.png');
    $bad = ApiTestHelpers::postFile(ApiTestHelpers::signedUrl('POST', 'upload', $fields, 'wrong'), $png, 'a.png');
    ApiTestHelpers::assertSuccess($good, 'Upload works without upload_origin');
    ApiTestHelpers::assertError($bad, 401, 'Bad signature still rejected');
    foreach ([$good, $bad] as $response) {
        $headers = array_change_key_case($response['headers'], CASE_LOWER);
        ApiTestHelpers::assertTrue(!isset($headers['access-control-allow-origin']), 'No CORS header without upload_origin');
    }
});
$badOrigins = [
    'with a path' => 'https://app.example.test/x',
    'wildcard' => '*',
    'with CRLF' => "https://a.test\r\nX-Injected: 1",
];
foreach ($badOrigins as $label => $origin) {
    $withAppDir(['api_key' => $key, 'upload_origin' => $origin], fn(string $dir) => null, function (string $dir) use ($label): void {
        ApiTestHelpers::assertError(ApiTestHelpers::apiPost('/list/', ['path' => '']), 500, "Rejected: upload_origin {$label}");
    });
}
echo "OK\n";

echo "All layout tests passed!\n";
