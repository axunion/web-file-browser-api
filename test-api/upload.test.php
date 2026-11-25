<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';
require_once __DIR__ . '/../src/Config.php';

/**
 * API Test: Signed upload URLs
 * Tests: /upload/
 */

const DATA_DIR = __DIR__ . '/storage/data';
const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const UPLOAD_ORIGIN = 'https://app.example.test';

echo "Testing signed upload URLs...\n";

$dir = DATA_DIR . '/upload-test';
@mkdir($dir);
$png = ApiTestHelpers::createTempFile(base64_decode(PNG_1X1), 'png');
$pdf = ApiTestHelpers::createTempFile("%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n", 'pdf');
$txt = ApiTestHelpers::createTempFile('plain text', 'txt');

/**
 * @param array<string, string> $overrides
 */
$url = function (array $overrides = [], ?string $secret = null): string {
    $fields = $overrides + [
        'path' => 'upload-test',
        'exp' => (string) (time() + 300),
        'max' => '1048576',
        'types' => '',
    ];
    $ordered = [];
    foreach (['path', 'exp', 'max', 'types'] as $key) {
        $ordered[$key] = $fields[$key];
    }

    return ApiTestHelpers::signedUrl('POST', 'upload', $ordered, $secret);
};
$header = function (array $response, string $name): ?string {
    $headers = array_change_key_case($response['headers'], CASE_LOWER);
    $value = $headers[strtolower($name)] ?? null;

    return is_array($value) ? implode(', ', $value) : $value;
};

try {
    // Test 1: Upload succeeds and is readable by the app origin only
    echo "  - Upload an image... ";
    $response = ApiTestHelpers::postFile($url(), $png, 'Photo.PNG');
    ApiTestHelpers::assertSuccess($response, 'Upload accepted');
    ApiTestHelpers::assertEquals('Photo.png', $response['json']['filename'] ?? null, 'Extension lowercased');
    ApiTestHelpers::assertTrue(is_file($dir . '/Photo.png'), 'File stored');
    ApiTestHelpers::assertEquals(UPLOAD_ORIGIN, $header($response, 'Access-Control-Allow-Origin'), 'CORS origin');
    ApiTestHelpers::assertEquals('Origin', $header($response, 'Vary'), 'Vary: Origin');
    $response = ApiTestHelpers::postFile($url(), $png, 'Photo.png');
    ApiTestHelpers::assertEquals('Photo_1.png', $response['json']['filename'] ?? null, 'Name conflict gets a suffix');
    echo "OK\n";

    // Test 2: A URL stays usable until it expires, and never overwrites
    echo "  - Reuse a URL before it expires... ";
    $reused = $url();
    ApiTestHelpers::assertSuccess(ApiTestHelpers::postFile($reused, $png, 'again.png'), 'First use accepted');
    $response = ApiTestHelpers::postFile($reused, $png, 'again.png');
    ApiTestHelpers::assertEquals('again_1.png', $response['json']['filename'] ?? null, 'Second use stored beside the first');
    echo "OK\n";

    // Test 3: Invalid, expired, or altered URLs are rejected alike
    echo "  - Reject bad signed URLs... ";
    $good = $url();
    $cases = [
        'expired' => $url(['exp' => (string) (time() - 1)]),
        'more than 15 minutes ahead' => $url(['exp' => (string) (time() + 900 + 60)]),
        'signed with the API key itself' => $url([], (string) (require __DIR__ . '/config.php')['api_key']),
        'max raised' => preg_replace('/max=\d+/', 'max=104857600', $good),
        'types widened' => $url(['types' => 'image/png']) . '&types=',
        'path altered' => preg_replace('/path=[^&]+/', 'path=directory', $good),
        'signature missing' => preg_replace('/&sig=[0-9a-f]+/', '', $good),
        'newline in a signed value' => $url(['path' => "upload-test\nx"]),
    ];
    foreach ($cases as $label => $bad) {
        $response = ApiTestHelpers::postFile((string) $bad, $png, 'bad.png');
        ApiTestHelpers::assertError($response, 401, "Rejected: {$label}");
        ApiTestHelpers::assertEquals('Unauthorized.', $response['json']['message'] ?? null, "Generic message: {$label}");
    }
    ApiTestHelpers::assertTrue(!is_file($dir . '/bad.png'), 'Nothing stored for bad URLs');
    ApiTestHelpers::assertEquals(UPLOAD_ORIGIN, $header($response, 'Access-Control-Allow-Origin'), 'Errors readable by the app');
    echo "OK\n";

    // Test 4: Signed limits are enforced
    echo "  - Enforce signed size and type limits... ";
    $response = ApiTestHelpers::postFile($url(['max' => '10']), $png, 'big.png');
    ApiTestHelpers::assertError($response, 413, 'File over the signed max');
    $response = ApiTestHelpers::postFile($url(['types' => 'image/png']), $pdf, 'doc.pdf');
    ApiTestHelpers::assertError($response, 400, 'Type outside the signed list');
    ApiTestHelpers::assertSuccess(ApiTestHelpers::postFile($url(['types' => 'image/png,application/pdf']), $pdf, 'doc.pdf'), 'Type inside the signed list');
    $response = ApiTestHelpers::postFile($url(), $txt, 'notes.png');
    ApiTestHelpers::assertError($response, 400, 'Content not in the allowlist, whatever the extension');
    echo "OK\n";

    // Test 5: Signed but invalid parameters are refused with 400, nothing stored
    echo "  - Reject invalid signed parameters... ";
    $invalid = [
        'max zero' => ['max' => '0'],
        'max over the server limit' => ['max' => (string) (Config::UPLOAD_MAX_SIZE + 1)],
        'type not allowed by the server' => ['types' => 'image/png,text/html'],
        'traversal' => ['path' => '../..'],
        'missing directory' => ['path' => 'upload-test/nope'],
        'symlinked directory leading out of storage' => ['path' => 'upload-test/out'],
    ];
    @symlink(sys_get_temp_dir(), $dir . '/out');
    ApiTestHelpers::assertTrue(is_link($dir . '/out'), 'Symlink fixture created');
    foreach ($invalid as $label => $override) {
        $response = ApiTestHelpers::postFile($url($override), $png, 'invalid.png');
        ApiTestHelpers::assertError($response, 400, "Rejected: {$label}");
    }
    $retry = $url();
    $response = ApiTestHelpers::postFile($retry, $png, 'wrong-field.png', 'upload');
    ApiTestHelpers::assertError($response, 400, 'File under another field name');
    ApiTestHelpers::assertSuccess(ApiTestHelpers::postFile($retry, $png, 'retry.png'), 'URL still usable after a request with no file field');
    $response = ApiTestHelpers::postFile($url(), $png, '.htaccess');
    ApiTestHelpers::assertError($response, 400, 'Dot-file name');
    echo "OK\n";

    // Test 6: Only POST
    echo "  - Reject other methods... ";
    $response = ApiTestHelpers::request('GET', $url());
    ApiTestHelpers::assertError($response, 405, 'GET rejected');
    ApiTestHelpers::assertEquals('POST', $header($response, 'Allow'), 'Allow: POST');
    echo "OK\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @unlink($dir . '/out');
    @rmdir($dir);
}

echo "All upload endpoint tests passed!\n";
