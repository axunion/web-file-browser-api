<?php

declare(strict_types=1);

/**
 * Upload limits and allowed MIME types for POST /upload.
 */
final class Config
{
    /**
     * Server-side ceiling for one uploaded file (in bytes); a signed upload URL's
     * `max` can only lower it. public/.htaccess and PHP's upload_max_filesize and
     * post_max_size must allow at least this much.
     */
    public const UPLOAD_MAX_SIZE = 100 * 1024 * 1024;

    /**
     * MIME types an upload may have, detected from content with finfo; a signed
     * upload URL's `types` can only narrow this list.
     */
    public const UPLOAD_ALLOWED_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/heic',
        'image/heif',
        'application/pdf',
        'video/mp4',
        'video/webm',
        'video/quicktime',
        'application/zip',
        'audio/mpeg',
        'audio/ogg',
        'audio/mp4',
        'audio/x-m4a',
        'audio/wav',
        'audio/x-wav',
    ];

    /**
     * Prevent instantiation of this utility class.
     */
    private function __construct() {}
}
