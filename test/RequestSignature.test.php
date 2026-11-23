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

echo "All RequestSignature tests passed.\n";
