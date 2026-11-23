<?php

declare(strict_types=1);

/**
 * Serves one stored file for GET /file: Range handling, response headers, and
 * streaming (docs/architecture.md, "Signed URLs").
 */
final class FileDownload
{
    private const CHUNK_SIZE = 65536;

    /** Media a browser may render in place; everything else downloads. */
    private const INLINE_PATTERN = '#^(image|video|audio)/|^application/pdf\z#';

    /**
     * Parse a Range header for a file of $size bytes.
     *
     * Only one `bytes=` range is honoured. A missing, malformed, or multi-range
     * header yields null (send the whole file, as RFC 9110 allows); a
     * syntactically valid range that lies outside the file yields false (416).
     *
     * @return array{int, int}|false|null Inclusive [start, end]
     */
    public static function parseRange(?string $header, int $size): array|false|null
    {
        if ($header === null || preg_match('/^bytes=([0-9]{0,18})-([0-9]{0,18})\z/', $header, $m) !== 1) {
            return null;
        }

        [, $first, $last] = $m;

        if ($first === '' && $last === '') {
            return null;
        }

        if ($first === '') {
            // Suffix range: the final N bytes.
            $length = (int) $last;

            if ($length === 0 || $size === 0) {
                return false;
            }

            return [max(0, $size - $length), $size - 1];
        }

        $start = (int) $first;

        if ($start >= $size) {
            return false;
        }

        $end = $last === '' ? $size - 1 : min((int) $last, $size - 1);

        return $end < $start ? null : [$start, $end];
    }

    /**
     * Build a Content-Disposition header value (RFC 6266) for a stored name:
     * an ASCII fallback plus the exact UTF-8 name, so no header injection is
     * possible whatever the name contains.
     */
    public static function contentDisposition(string $mime, string $name): string
    {
        $inline = preg_match(self::INLINE_PATTERN, $mime) === 1;

        $fallback = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) ?? 'file';

        return ($inline ? 'inline' : 'attachment')
            . '; filename="' . $fallback . '"'
            . "; filename*=UTF-8''" . rawurlencode($name);
    }

    /**
     * Stream $realPath (an existing regular file) with the headers the design
     * requires, honouring Range. Caching is bounded by the URL's expiry.
     */
    public static function send(string $realPath, int $exp, int $now): never
    {
        $size = filesize($realPath);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($realPath);
        $handle = fopen($realPath, 'rb');

        if ($size === false || $handle === false) {
            throw new RuntimeException('The file could not be read.');
        }

        $mime = is_string($mime) ? $mime : 'application/octet-stream';
        $rangeHeader = is_string($_SERVER['HTTP_RANGE'] ?? null) ? $_SERVER['HTTP_RANGE'] : null;
        $range = self::parseRange($rangeHeader, $size);

        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'");
        header('Cross-Origin-Resource-Policy: cross-origin');
        header('Cache-Control: private, max-age=' . max(0, $exp - $now));
        header('Accept-Ranges: bytes');

        if ($range === false) {
            fclose($handle);
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }

        [$start, $end] = $range ?? [0, $size - 1];
        $length = $size === 0 ? 0 : $end - $start + 1;

        http_response_code($range === null ? 200 : 206);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . self::contentDisposition($mime, basename($realPath)));
        header('Content-Length: ' . $length);

        if ($range !== null) {
            header("Content-Range: bytes {$start}-{$end}/{$size}");
        }

        fseek($handle, $start);
        $remaining = $length;

        while ($remaining > 0 && !feof($handle)) {
            $chunk = fread($handle, min(self::CHUNK_SIZE, $remaining));

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk;
            $remaining -= strlen($chunk);
            flush();
        }

        fclose($handle);
        exit;
    }
}
