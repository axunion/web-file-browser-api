<?php

declare(strict_types=1);

define('TESTING_MODE', true);

require_once __DIR__ . '/TestHelpers.php';
require_once __DIR__ . '/../src/bootstrap.php';

$now = 1_700_000_000;

// ---------- isApiKeyValid ----------

$key = str_repeat('k', 32);

assertEquals(true, isApiKeyValid($key, "Bearer {$key}"), 'API key: Bearer token accepted');
assertEquals(true, isApiKeyValid($key, "bearer {$key}"), 'API key: scheme is case-insensitive');
foreach (['', $key, "Bearer", "Bearer ", "Bearer  {$key}", "Bearer {$key} ", "Bearer {$key}\n", "Basic {$key}", "Bearer " . strtoupper($key), "Bearer " . substr($key, 0, -1), "Bearer {$key}x"] as $header) {
    assertEquals(false, isApiKeyValid($key, $header), 'API key: header ' . json_encode($header) . ' rejected');
}

// ---------- isSignedUrlValid ----------

$urlSecret = str_repeat('u', 32);
$exp = (string) ($now + 3600);
$lines = ['GET', '/file', 'docs/a.txt', $exp];
$urlSig = hash_hmac('sha256', implode("\n", $lines), $urlSecret);

assertEquals(true, isSignedUrlValid($urlSecret, $lines, $exp, $urlSig, 86400, $now), 'signed URL: valid accepted');
assertEquals(true, isSignedUrlValid($urlSecret, $lines, $exp, $urlSig, 3600, $now), 'signed URL: exp exactly at the lifetime limit accepted');
assertEquals(false, isSignedUrlValid($urlSecret, $lines, $exp, $urlSig, 3599, $now), 'signed URL: exp past the lifetime limit rejected');
assertEquals(false, isSignedUrlValid($urlSecret, $lines, $exp, $urlSig, 86400, (int) $exp), 'signed URL: exp equal to now rejected');
assertEquals(false, isSignedUrlValid($urlSecret, ['GET', '/file', 'docs/b.txt', $exp], $exp, $urlSig, 86400, $now), 'signed URL: lines are bound');
assertEquals(false, isSignedUrlValid($key, $lines, $exp, $urlSig, 86400, $now), 'signed URL: secret is bound');
foreach (['', '-1', '1e9', $exp . "\n", '0x10'] as $badExp) {
    $badLines = ['GET', '/file', 'docs/a.txt', $badExp];
    $badSig = hash_hmac('sha256', implode("\n", $badLines), $urlSecret);
    assertEquals(false, isSignedUrlValid($urlSecret, $badLines, $badExp, $badSig, 86400, $now), "signed URL: exp '{$badExp}' rejected");
}
foreach ([$urlSig . "\n", strtoupper($urlSig), substr($urlSig, 0, 63)] as $badSig) {
    assertEquals(false, isSignedUrlValid($urlSecret, $lines, $exp, $badSig, 86400, $now), 'signed URL: malformed signature rejected');
}

echo "All Auth tests passed.\n";
