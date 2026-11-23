<?php

declare(strict_types=1);

validateMethod(['POST']);

try {
    if (!isset($_FILES['file'])) {
        throw new ValidationException('No file uploaded.');
    }

    $validator = new UploadValidator(
        allowedMimeTypes: Config::SINGLE_UPLOAD_ALLOWED_TYPES,
        maxFileSize: Config::SINGLE_FILE_MAX_SIZE
    );

    $subPath = getInput(INPUT_POST, 'path', '');
    $targetDir = resolvePath($subPath);

    $validator->validate($_FILES['file']);
    $storedPath = $validator->uploadFile($targetDir, $_FILES['file']);

    sendSuccess(['filename' => basename($storedPath)]);
} catch (Throwable $e) {
    handleError($e);
}
