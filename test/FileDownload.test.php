<?php

declare(strict_types=1);

define('TESTING_MODE', true);

require_once __DIR__ . '/TestHelpers.php';
require_once __DIR__ . '/../src/bootstrap.php';

// ---------- parseRange ----------

$cases = [
    'no header' => [null, 100, null],
    'first bytes' => ['bytes=0-9', 100, [0, 9]],
    'open-ended' => ['bytes=90-', 100, [90, 99]],
    'end clamped to size' => ['bytes=90-500', 100, [90, 99]],
    'suffix' => ['bytes=-10', 100, [90, 99]],
    'suffix longer than file' => ['bytes=-500', 100, [0, 99]],
    'single byte' => ['bytes=99-99', 100, [99, 99]],
    'start at size' => ['bytes=100-', 100, false],
    'zero-length suffix' => ['bytes=-0', 100, false],
    'any range of an empty file' => ['bytes=0-', 0, false],
    'suffix of an empty file' => ['bytes=-5', 0, false],
    'end before start' => ['bytes=9-0', 100, null],
    'multiple ranges' => ['bytes=0-1,5-6', 100, null],
    'other unit' => ['items=0-9', 100, null],
    'bare dash' => ['bytes=-', 100, null],
    'whitespace' => ['bytes= 0-9', 100, null],
    'trailing newline' => ["bytes=0-9\n", 100, null],
    'negative' => ['bytes=-1-5', 100, null],
    'overlong number' => ['bytes=0-1234567890123456789', 100, null],
];
foreach ($cases as $label => [$header, $size, $expected]) {
    assertEquals($expected, FileDownload::parseRange($header, $size), "parseRange: {$label}");
}

// ---------- contentDisposition ----------

assertEquals(
    "inline; filename=\"a.png\"; filename*=UTF-8''a.png",
    FileDownload::contentDisposition('image/png', 'a.png'),
    'contentDisposition: image inline'
);
foreach (['video/mp4', 'audio/mpeg', 'application/pdf'] as $mime) {
    assertEquals(true, str_starts_with(FileDownload::contentDisposition($mime, 'x'), 'inline;'), "contentDisposition: {$mime} inline");
}
foreach (['text/plain', 'text/html', 'application/zip', 'application/pdfx'] as $mime) {
    assertEquals(true, str_starts_with(FileDownload::contentDisposition($mime, 'x'), 'attachment;'), "contentDisposition: {$mime} attachment");
}
assertEquals(
    "attachment; filename=\"a_b_c__d\"; filename*=UTF-8''a%22b%5Cc%0D%0Ad",
    FileDownload::contentDisposition('text/plain', "a\"b\\c\r\nd"),
    'contentDisposition: quotes, backslashes, and CR/LF never reach the header raw'
);
assertEquals(
    "attachment; filename=\"___.txt\"; filename*=UTF-8''%E6%97%A5.txt",
    FileDownload::contentDisposition('text/plain', '日.txt'),
    'contentDisposition: non-ASCII replaced in fallback, exact in filename*'
);

echo "All FileDownload tests passed.\n";
