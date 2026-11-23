<?php

declare(strict_types=1);

define('TESTING_MODE', true);

require_once __DIR__ . '/TestHelpers.php';
require_once __DIR__ . '/../src/bootstrap.php';

$secret = str_repeat('s', 32);
$now = 1_700_000_000;
$body = '{"path":"docs"}';
$sign = fn(string $path, string $ts, string $b): string =>
    hash_hmac('sha256', "POST\n{$path}\n{$ts}\n" . hash('sha256', $b), str_repeat('s', 32));
$valid = $sign('/list', (string) $now, $body);

assertEquals(true, isRequestSignatureValid($secret, '/list', (string) $now, $valid, $body, $now), 'signature: valid request accepted');

// Every signed component is bound
assertEquals(false, isRequestSignatureValid($secret, '/delete', (string) $now, $valid, $body, $now), 'signature: path is bound');
assertEquals(false, isRequestSignatureValid($secret, '/list', (string) ($now + 1), $valid, $body, $now), 'signature: timestamp is bound');
assertEquals(false, isRequestSignatureValid($secret, '/list', (string) $now, $valid, $body . ' ', $now), 'signature: body is bound');
assertEquals(false, isRequestSignatureValid(str_repeat('t', 32), '/list', (string) $now, $valid, $body, $now), 'signature: secret is bound');

// Skew window is inclusive at 300 seconds
foreach ([-300, 300] as $offset) {
    $ts = (string) ($now + $offset);
    assertEquals(true, isRequestSignatureValid($secret, '/list', $ts, $sign('/list', $ts, $body), $body, $now), "signature: skew {$offset}s accepted");
}
foreach ([-301, 301] as $offset) {
    $ts = (string) ($now + $offset);
    assertEquals(false, isRequestSignatureValid($secret, '/list', $ts, $sign('/list', $ts, $body), $body, $now), "signature: skew {$offset}s rejected");
}

// Malformed inputs are rejected even when the HMAC would match
foreach (['', '-1', '1e9', "1700000000\n", ' 1700000000', '1700000000 ', '0x10', '1234567890123'] as $ts) {
    assertEquals(false, isRequestSignatureValid($secret, '/list', $ts, $sign('/list', $ts, $body), $body, $now), "signature: timestamp '{$ts}' rejected");
}
foreach (['', $valid . "\n", strtoupper($valid), substr($valid, 0, 63), $valid . '0', str_repeat('g', 64)] as $sig) {
    assertEquals(false, isRequestSignatureValid($secret, '/list', (string) $now, $sig, $body, $now), 'signature: malformed signature rejected');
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
assertEquals(false, isSignedUrlValid($secret, $lines, $exp, $urlSig, 86400, $now), 'signed URL: secret is bound');
foreach (['', '-1', '1e9', $exp . "\n", '0x10'] as $badExp) {
    $badLines = ['GET', '/file', 'docs/a.txt', $badExp];
    $badSig = hash_hmac('sha256', implode("\n", $badLines), $urlSecret);
    assertEquals(false, isSignedUrlValid($urlSecret, $badLines, $badExp, $badSig, 86400, $now), "signed URL: exp '{$badExp}' rejected");
}
foreach ([$urlSig . "\n", strtoupper($urlSig), substr($urlSig, 0, 63)] as $badSig) {
    assertEquals(false, isSignedUrlValid($urlSecret, $lines, $exp, $badSig, 86400, $now), 'signed URL: malformed signature rejected');
}

echo "All RequestSignature tests passed.\n";
