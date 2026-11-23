<?php

declare(strict_types=1);

require_once __DIR__ . '/TestSetup.php';
require_once __DIR__ . '/ApiTestHelpers.php';

/**
 * API Test: Signed download URLs
 * Tests: /file/
 */

const DATA_DIR = __DIR__ . '/storage/data';
const TRASH_DIR = __DIR__ . '/storage/trash';
const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

echo "Testing signed download URLs...\n";

$dir = DATA_DIR . '/file-test';
@mkdir($dir);
$text = "0123456789abcdefghij";
file_put_contents($dir . '/notes.txt', $text);
file_put_contents($dir . '/pixel.png', base64_decode(PNG_1X1));
file_put_contents($dir . '/résumé;x.txt', 'x');
file_put_contents($dir . '/empty.txt', '');
file_put_contents(TRASH_DIR . '/file-test-trashed.txt', 'trashed');
@symlink('/etc/hostname', $dir . '/escape.txt');
file_put_contents($dir . '/.hidden', 'secret');
@symlink($dir . '/.hidden', $dir . '/alias.txt');

$url = fn(string $path, ?int $exp = null, ?string $secret = null): string =>
    ApiTestHelpers::signedUrl('GET', 'file', ['path' => $path, 'exp' => (string) ($exp ?? time() + 3600)], $secret);
$header = function (array $response, string $name): ?string {
    $headers = array_change_key_case($response['headers'], CASE_LOWER);
    $value = $headers[strtolower($name)] ?? null;

    return is_array($value) ? implode(', ', $value) : $value;
};

try {
    // Test 1: Full download with the required headers
    echo "  - Download a file... ";
    $response = ApiTestHelpers::request('GET', $url('file-test/notes.txt', time() + 600));
    ApiTestHelpers::assertEquals(200, $response['code'], 'Download succeeds');
    ApiTestHelpers::assertEquals($text, $response['body'], 'Body is the file content');
    ApiTestHelpers::assertTrue(
        str_starts_with((string) $header($response, 'Content-Type'), 'text/plain'),
        'Content-Type from finfo'
    );
    ApiTestHelpers::assertEquals('nosniff', $header($response, 'X-Content-Type-Options'), 'nosniff');
    ApiTestHelpers::assertEquals("sandbox; default-src 'none'", $header($response, 'Content-Security-Policy'), 'Sandbox CSP');
    ApiTestHelpers::assertEquals('bytes', $header($response, 'Accept-Ranges'), 'Accept-Ranges');
    $cache = (string) $header($response, 'Cache-Control');
    ApiTestHelpers::assertTrue(
        preg_match('/^private, max-age=(\d+)$/', $cache, $m) === 1 && (int) $m[1] <= 600 && (int) $m[1] >= 590,
        "Cache bounded by expiry ({$cache})"
    );
    ApiTestHelpers::assertTrue(
        str_starts_with((string) $header($response, 'Content-Disposition'), 'attachment;'),
        'Text downloads as an attachment'
    );
    ApiTestHelpers::assertTrue($header($response, 'Access-Control-Allow-Origin') === null, 'No CORS header');
    echo "OK\n";

    // Test 2: Media is inline; names are encoded safely
    echo "  - Disposition for media and unusual names... ";
    $response = ApiTestHelpers::request('GET', $url('file-test/pixel.png'));
    ApiTestHelpers::assertEquals('image/png', $header($response, 'Content-Type'), 'PNG detected');
    ApiTestHelpers::assertTrue(str_starts_with((string) $header($response, 'Content-Disposition'), 'inline;'), 'Image is inline');
    $response = ApiTestHelpers::request('GET', $url('file-test/résumé;x.txt'));
    ApiTestHelpers::assertEquals(
        "attachment; filename=\"r__sum__;x.txt\"; filename*=UTF-8''r%C3%A9sum%C3%A9%3Bx.txt",
        $header($response, 'Content-Disposition'),
        'Non-ASCII characters are encoded'
    );
    echo "OK\n";

    // Test 3: Range requests
    echo "  - Range requests... ";
    $ranges = [
        'bytes=0-3' => [206, '0123', 'bytes 0-3/20'],
        'bytes=15-' => [206, 'fghij', 'bytes 15-19/20'],
        'bytes=-4' => [206, 'ghij', 'bytes 16-19/20'],
        'bytes=18-999' => [206, 'ij', 'bytes 18-19/20'],
        'bytes=0-1,4-5' => [200, $text, null],
        'bytes=5-2' => [200, $text, null],
        'items=0-3' => [200, $text, null],
        'bytes=20-' => [416, '', 'bytes */20'],
        'bytes=-0' => [416, '', 'bytes */20'],
    ];
    foreach ($ranges as $range => [$code, $body, $contentRange]) {
        $response = ApiTestHelpers::request('GET', $url('file-test/notes.txt'), '', ['Range' => $range]);
        ApiTestHelpers::assertEquals($code, $response['code'], "Status for {$range}");
        ApiTestHelpers::assertEquals($body, $response['body'], "Body for {$range}");
        ApiTestHelpers::assertEquals($contentRange, $header($response, 'Content-Range'), "Content-Range for {$range}");
    }
    $response = ApiTestHelpers::request('GET', $url('file-test/empty.txt'));
    ApiTestHelpers::assertEquals(200, $response['code'], 'Empty file downloads');
    ApiTestHelpers::assertEquals('', $response['body'], 'Empty body');
    echo "OK\n";

    // Test 4: Trash files are downloadable
    echo "  - Download from trash... ";
    $response = ApiTestHelpers::request('GET', $url('trash/file-test-trashed.txt'));
    ApiTestHelpers::assertEquals('trashed', $response['body'], 'Trash file served');
    echo "OK\n";

    // Test 5: Invalid, expired, or altered URLs are rejected alike
    echo "  - Reject bad signed URLs... ";
    $good = $url('file-test/notes.txt');
    $cases = [
        'expired' => $url('file-test/notes.txt', time() - 1),
        'expiring now' => $url('file-test/notes.txt', time()),
        'more than 24 hours ahead' => $url('file-test/notes.txt', time() + 86400 + 60),
        'signed with the Worker secret' => $url('file-test/notes.txt', null, (string) (require __DIR__ . '/config.php')['worker_secret']),
        'path altered' => str_replace('notes.txt', 'pixel.png', $good),
        'exp altered' => preg_replace('/exp=(\d+)/', 'exp=' . (time() + 7200), $good),
        'signature missing' => preg_replace('/&sig=[0-9a-f]+/', '', $good),
        'signature uppercased' => preg_replace_callback('/sig=([0-9a-f]+)/', fn($m) => 'sig=' . strtoupper($m[1]), $good),
        'path given twice' => $good . '&path[]=x',
        'newline in path' => $url("file-test/notes.txt\n1"),
        'signed for another method' => ApiTestHelpers::signedUrl('POST', 'file', ['path' => 'file-test/notes.txt', 'exp' => (string) (time() + 60)]),
    ];
    foreach ($cases as $label => $bad) {
        $response = ApiTestHelpers::request('GET', (string) $bad);
        ApiTestHelpers::assertError($response, 401, "Rejected: {$label}");
        ApiTestHelpers::assertEquals('Unauthorized.', $response['json']['message'] ?? null, "Generic message: {$label}");
    }
    echo "OK\n";

    // Test 6: Signed but unservable paths
    echo "  - Refuse paths that are not stored files... ";
    $notServed = [
        'directory' => ['file-test', 404],
        'data root' => ['', 404],
        'missing file' => ['file-test/nope.txt', 404],
        'symlink out of storage' => ['file-test/escape.txt', 404],
        'lock file' => ['file-test/.seq_lock', 400],
        'symlink to a dot-file in storage' => ['file-test/alias.txt', 400],
        'traversal' => ['../config.php', 400],
        'traversal from trash' => ['trash/../config.php', 400],
    ];
    file_put_contents($dir . '/.seq_lock', '');
    ApiTestHelpers::assertTrue(is_link($dir . '/escape.txt') && is_link($dir . '/alias.txt'), 'Symlink fixtures created');
    foreach ($notServed as $label => [$path, $code]) {
        $response = ApiTestHelpers::request('GET', $url($path));
        ApiTestHelpers::assertError($response, $code, "Refused: {$label}");
        ApiTestHelpers::assertTrue(!str_contains($response['body'], '/storage'), "No path revealed: {$label}");
    }
    echo "OK\n";

    // Test 7: Only GET
    echo "  - Reject other methods... ";
    $response = ApiTestHelpers::request('POST', $url('file-test/notes.txt'));
    ApiTestHelpers::assertError($response, 405, 'POST rejected');
    ApiTestHelpers::assertEquals('GET', $header($response, 'Allow'), 'Allow: GET');
    echo "OK\n";
} finally {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file) || is_link($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
    @unlink(TRASH_DIR . '/file-test-trashed.txt');
}

echo "All file endpoint tests passed!\n";
