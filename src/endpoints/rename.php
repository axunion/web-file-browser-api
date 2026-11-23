<?php

declare(strict_types=1);

try {
    $subPath     = jsonInput('path');
    $currentName = jsonInput('name');
    $newName     = jsonInput('newName');

    if ($currentName === '') {
        throw new ValidationException('Current file name is required.');
    }

    if ($newName === '') {
        throw new ValidationException('New file name is required.');
    }

    PathSecurity::validateFileName($currentName);

    $targetDir = resolvePath($subPath);

    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        throw new RuntimeException('Specified path is not a writable directory.');
    }

    $renamedPath = FileOperations::rename($targetDir, $currentName, $newName);

    sendSuccess([
        'path'     => $subPath,
        'filename' => basename($renamedPath),
    ]);
} catch (Throwable $e) {
    handleError($e);
}
