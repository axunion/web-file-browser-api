<?php

declare(strict_types=1);

/**
 * Validates uploaded files (MIME type, size, etc.).
 */
final class UploadValidator
{
    private const UPLOAD_ERROR_MESSAGES = [
        UPLOAD_ERR_INI_SIZE   => 'The uploaded file exceeds the upload_max_filesize directive.',
        UPLOAD_ERR_FORM_SIZE  => 'The uploaded file exceeds the MAX_FILE_SIZE directive.',
        UPLOAD_ERR_PARTIAL    => 'The uploaded file was only partially uploaded.',
        UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder.',
        UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
        UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload.',
    ];

    private ?finfo $finfo = null;

    /**
     * @param list<string> $allowedMimeTypes
     */
    public function __construct(
        private readonly array $allowedMimeTypes,
        private readonly int $maxFileSize
    ) {}

    /**
     * Validate a single uploaded file.
     *
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file File array from $_FILES
     * @return void
     * @throws ValidationException If validation fails
     */
    public function validate(array $file): void
    {
        $this->checkUploadError($file['error']);
        $this->checkIsUploaded($file['tmp_name']);
        PathSecurity::validateFileName($file['name']);
        $this->checkFileSize($file['size']);
        $this->checkMimeType($file['tmp_name']);
    }

    /**
     * Upload a validated file to target directory with sequential naming.
     *
     * @param string $targetDir Target directory path
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file File array from $_FILES
     * @return string           Final file path after upload
     * @throws RuntimeException If upload fails
     */
    public function uploadFile(string $targetDir, array $file): string
    {
        if (!is_dir($targetDir) || !is_writable($targetDir)) {
            throw new RuntimeException('Target path is not a writable directory.');
        }

        return PathSecurity::constructSequentialFilePath(
            $targetDir,
            $file['name'],
            function (string $destPath) use ($file): void {
                if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                    throw new RuntimeException('Failed to store the uploaded file.');
                }
            }
        );
    }

    private function checkUploadError(int $errorCode): void
    {
        if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
            throw new FileTooLargeException(self::UPLOAD_ERROR_MESSAGES[$errorCode]);
        }

        if ($errorCode !== UPLOAD_ERR_OK) {
            $message = self::UPLOAD_ERROR_MESSAGES[$errorCode] ?? 'Unknown upload error.';
            throw new ValidationException($message);
        }
    }

    private function checkIsUploaded(string $tmpName): void
    {
        if (!is_uploaded_file($tmpName)) {
            throw new ValidationException('Invalid uploaded file.');
        }
    }

    private function checkFileSize(int $size): void
    {
        if ($size > $this->maxFileSize) {
            throw new FileTooLargeException("File exceeds the {$this->maxFileSize}-byte limit.");
        }
    }

    private function checkMimeType(string $tmpName): void
    {
        $this->finfo ??= new finfo(FILEINFO_MIME_TYPE);
        $mime = $this->finfo->file($tmpName);

        if ($mime === false || !in_array($mime, $this->allowedMimeTypes, true)) {
            throw new ValidationException('File type not allowed.');
        }
    }
}
