<?php

declare(strict_types=1);

define('TESTING_MODE', true);

require_once __DIR__ . '/TestHelpers.php';
require_once __DIR__ . '/../src/bootstrap.php';

// ---------- UploadValidator Tests ----------

// Setup temporary directory
$uploadDir = sys_get_temp_dir() . '/upload_test_' . uniqid();
mkdir($uploadDir, 0777, true);
$realUploadDir = realpath($uploadDir) ?: $uploadDir;

$validator = new UploadValidator(
    allowedMimeTypes: ['image/jpeg', 'image/png'],
    maxFileSize: 1024 * 1024 // 1MB
);

// Test 1: checkUploadError - no file uploaded
assertException(
    fn() => $validator->validate([
        'name'     => 'test.jpg',
        'type'     => 'image/jpeg',
        'tmp_name' => '/tmp/mock',
        'error'    => UPLOAD_ERR_NO_FILE,
        'size'     => 0,
    ]),
    'UploadValidator: UPLOAD_ERR_NO_FILE detected',
    ValidationException::class
);

// Test 2: checkUploadError - partial upload
assertException(
    fn() => $validator->validate([
        'name'     => 'test.jpg',
        'type'     => 'image/jpeg',
        'tmp_name' => '/tmp/mock',
        'error'    => UPLOAD_ERR_PARTIAL,
        'size'     => 0,
    ]),
    'UploadValidator: UPLOAD_ERR_PARTIAL detected',
    ValidationException::class
);

// Upload size errors reported by PHP are a 413, not a generic 400
foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $error) {
    assertException(
        fn() => $validator->validate([
            'name'     => 'test.jpg',
            'type'     => 'image/jpeg',
            'tmp_name' => '/tmp/mock',
            'error'    => $error,
            'size'     => 0,
        ]),
        "UploadValidator: upload error {$error} is FileTooLargeException",
        FileTooLargeException::class
    );
}

// Note: checkIsUploaded, checkFileSize, and checkMimeType in validate() require
// a real HTTP-uploaded file (is_uploaded_file check); test-api/upload.test.php
// covers them.

echo "PASS: UploadValidator constructor accepts parameters\n";
echo "All UploadValidator tests passed.\n";

// Cleanup
rrmdir($realUploadDir);
