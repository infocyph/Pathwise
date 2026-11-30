<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\StreamHandler\Concerns;

use Infocyph\Pathwise\Exceptions\FileSizeExceededException;
use Infocyph\Pathwise\Exceptions\UploadException;
use Infocyph\Pathwise\Security\LocalPathContainment;
use Infocyph\Pathwise\StreamHandler\MalwareScanMode;
use Infocyph\Pathwise\StreamHandler\MalwareScanRequest;
use Infocyph\Pathwise\StreamHandler\MalwareScanVerdict;
use Infocyph\Pathwise\Utils\ExtensionPolicy;
use Infocyph\Pathwise\Utils\PathHelper;

/**
 * @phpstan-type UploadInput array{
 *     error: int,
 *     size: int|numeric-string,
 *     tmp_name: string,
 *     name: string
 * }
 */
trait UploadProcessorValidationConcern
{
    use StorageContextRoutingConcern;
    use UploadPublicationConcern;
    use UploadTrustPolicyConcern;

    /**
     * Get a unique destination for the uploaded file.
     *
     * @throws UploadException
     * @throws \League\Flysystem\FilesystemException|\League\Flysystem\UnableToCreateDirectory
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function buildDestination(string $fileName): string
    {
        $subDir = $this->useDateDirectories ? date('Y/m/d') : '';
        $destinationDir = $subDir !== ''
            ? PathHelper::join($this->uploadDir, $subDir)
            : $this->uploadDir;
        $directRoot = $this->storageDirectLocalPath($this->uploadDir);
        $directDirectory = $this->storageDirectLocalPath($destinationDir);
        if (
            $directRoot !== null
            && $directDirectory !== null
            && !LocalPathContainment::isSameOrDescendant($directRoot, $directDirectory)
        ) {
            throw new UploadException('Upload directory escaped the configured root.');
        }

        $created = false;
        if (!$this->storageDirectoryExists($destinationDir)) {
            $this->storageCreateDirectory($destinationDir);
            $created = true;
        }

        if (
            $directRoot !== null
            && $directDirectory !== null
            && !LocalPathContainment::isSameOrDescendant($directRoot, $directDirectory)
        ) {
            throw new UploadException('Upload directory escaped the configured root.');
        }
        if ($created) {
            $this->securePublishedDirectory($destinationDir);
        }

        return PathHelper::join($destinationDir, $fileName);
    }

    private function cleanupMalwareScanInput(string $path, string $directory): void
    {
        if (is_file($path) || is_link($path)) {
            $this->runSilently(static fn(): bool => unlink($path));
        }
        if (is_dir($directory) && !is_link($directory)) {
            $this->runSilently(static fn(): bool => rmdir($directory));
        }
    }

    /**
     * @throws UploadException
     * @throws \RuntimeException
     */
    private function copyStorageInspectionInput(
        string $filePath,
        string $target,
        string $mode,
        int $expectedSize,
        string $failureMessage,
    ): void {
        if ($expectedSize < 0) {
            throw new UploadException($failureMessage);
        }

        $source = $this->storageReadStream($filePath);

        try {
            $destination = fopen($target, $mode);
            if (!is_resource($destination)) {
                throw new UploadException($failureMessage);
            }

            try {
                $limit = $expectedSize === PHP_INT_MAX ? -1 : $expectedSize + 1;
                if (stream_copy_to_stream($source, $destination, $limit) !== $expectedSize || !fflush($destination)) {
                    throw new UploadException($failureMessage);
                }
            } finally {
                fclose($destination);
            }
        } finally {
            fclose($source);
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\League\Flysystem\UnableToDeleteFile
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function deleteIncomingFile(string $path): void
    {
        if ($this->storageFileExists($path)) {
            $this->storageDelete($path);
        }
    }

    /**
     * Ensure the upload directory exists.
     *
     * @throws \League\Flysystem\FilesystemException|\League\Flysystem\UnableToCreateDirectory
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function ensureUploadDirectoryExists(): void
    {
        // Validate local context containment before any adapter mutation.
        $this->storageDirectLocalPath($this->uploadDir);
        if (!$this->storageDirectoryExists($this->uploadDir)) {
            $this->storageCreateDirectory($this->uploadDir);
        }
    }

    /**
     * @throws UploadException
     * @throws \League\Flysystem\FilesystemException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function finalizeIncomingFile(string $source, string $extension): string
    {
        if ($this->namingStrategy === 'hash') {
            $fileName = $this->generateFileName($source, $extension);
            $destination = $this->buildDestination($fileName);
            $directDestination = $this->storageDirectLocalPath($destination);
            if ($directDestination !== null && is_link($directDestination)) {
                throw new UploadException('Upload publication target cannot be a symbolic link.');
            }
            if (!$this->storageFileExists($destination)) {
                $this->publishIncomingFile($source, $destination);

                return $destination;
            }

            $destinationChecksum = $this->storageChecksum($destination, 'sha256');
            $sourceChecksum = $this->storageChecksum($source, 'sha256');
            if (
                is_string($destinationChecksum)
                && is_string($sourceChecksum)
                && hash_equals($destinationChecksum, $sourceChecksum)
            ) {
                $this->deleteIncomingFile($source);

                return $destination;
            }

            throw new UploadException('A file-name collision was detected for different content.');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $destination = $this->buildDestination($this->generateFileName(null, $extension));
            if (!$this->storageFileExists($destination)) {
                $this->publishIncomingFile($source, $destination);

                return $destination;
            }
        }

        throw new UploadException('Unable to allocate a unique upload destination.');
    }

    /**
     * Get the MIME type of a file.
     *
     * @throws UploadException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function getFileMimeType(string $filePath): string
    {
        $mimeType = $this->storageMimeType($filePath);
        if ($mimeType === null) {
            throw new UploadException('Unable to determine file MIME type.');
        }

        return $mimeType;
    }

    /** Check if a file is an image. */
    private function isImage(string $fileType): bool
    {
        return str_starts_with($fileType, 'image/');
    }

    /**
     * @throws UploadException
     */
    private function malwareScanDigest(string $path): string
    {
        $digest = hash_file('sha256', $path);
        if (!is_string($digest)) {
            throw new UploadException('Unable to verify malware scan input integrity.');
        }

        return $digest;
    }

    /**
     * @return array{string, string}
     * @throws UploadException
     * @throws \Throwable
     */
    private function materializeMalwareScanInput(string $filePath, int $expectedSize): array
    {
        $root = PathHelper::toAbsolutePath(sys_get_temp_dir());
        $directory = '';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = PathHelper::join($root, 'pathwise-scan-' . bin2hex(random_bytes(16)));
            if ($this->runSilently(static fn(): bool => mkdir($candidate, 0700))) {
                $directory = $candidate;

                break;
            }
        }

        if ($directory === '') {
            throw new UploadException('Unable to allocate malware scan staging directory.');
        }

        $target = PathHelper::join($directory, 'payload');

        try {
            $this->copyStorageInspectionInput($filePath, $target, 'xb', $expectedSize, 'Unable to prepare malware scan input.');
            if (!$this->runSilently(static fn(): bool => chmod($target, 0600))) {
                throw new UploadException('Unable to secure malware scan input.');
            }
        } catch (\Throwable $exception) {
            $this->cleanupMalwareScanInput($target, $directory);

            throw $exception;
        }

        return [$target, $directory];
    }

    /**
     * @throws UploadException
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|\League\Flysystem\UnableToWriteFile|\League\Flysystem\UnableToDeleteFile
     * @throws \RuntimeException
     */
    private function moveIncomingFile(string $source, string $destination): void
    {
        $directDestination = $this->storageDirectLocalPath($destination);
        if (is_uploaded_file($source)) {
            if ($directDestination !== null && move_uploaded_file($source, $directDestination)) {
                $this->secureUploadStagingFile($destination);

                return;
            }

            $stream = fopen($source, 'rb');
            if (is_resource($stream)) {
                try {
                    $this->storageWriteStream($destination, $stream);
                } finally {
                    /** @psalm-var resource|closed-resource $stream */
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                $this->unlinkFileSilently($source);
                $this->secureUploadStagingFile($destination);

                return;
            }

            throw new UploadException('Failed to move uploaded file.');
        }

        $directSource = $this->storageDirectLocalPath($source);
        if (
            $directSource !== null
            && $directDestination !== null
            && $this->runSilently(static fn(): bool => rename($directSource, $directDestination))
        ) {
            $this->secureUploadStagingFile($destination);

            return;
        }

        try {
            $this->storageCopy($source, $destination);
        } catch (\Throwable $cause) {
            throw new UploadException('Failed to move incoming file.', 0, $cause);
        }

        $this->storageDelete($source);
        $this->secureUploadStagingFile($destination);
    }

    private function normalizeExtension(string $extension): string
    {
        return strtolower(ltrim(trim($extension), '.'));
    }

    /**
     * @param array<int, string> $extensions
     * @return list<string>
     */
    private function normalizeExtensions(array $extensions): array
    {
        $normalized = [];
        foreach ($extensions as $extension) {
            $candidate = $this->normalizeExtension($extension);
            if ($candidate === '') {
                continue;
            }
            $normalized[] = $candidate;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @throws UploadException
     */
    private function normalizeUploadSize(int|string $size): int
    {
        if (is_int($size)) {
            if ($size < 0) {
                throw new UploadException('Invalid upload size metadata.');
            }

            return $size;
        }

        if (preg_match('/^(?:0|[1-9][0-9]*)$/', $size) !== 1) {
            throw new UploadException('Invalid upload size metadata.');
        }

        $normalized = filter_var($size, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_int($normalized)) {
            throw new UploadException('Invalid upload size metadata.');
        }

        return $normalized;
    }

    /**
     * @throws UploadException
     */
    private function performMalwareScan(
        \Infocyph\Pathwise\StreamHandler\MalwareScannerInterface $scanner,
        MalwareScanRequest $request,
    ): MalwareScanVerdict {
        try {
            return $scanner->scan($request);
        } catch (\Throwable $exception) {
            throw new UploadException('Malware scanner failed.', 0, $exception);
        }
    }

    /**
     * @return array{string, bool}
     *
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function prepareImagePathForInspection(string $filePath, int $expectedSize): array
    {
        $directLocalPath = $this->storageDirectLocalPath($filePath);
        if ($directLocalPath !== null && is_file($directLocalPath)) {
            return [$directLocalPath, false];
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'pathwise_img_');
        if ($tempFile === false) {
            throw new UploadException('Unable to create temporary file for image validation.');
        }

        try {
            $this->copyStorageInspectionInput($filePath, $tempFile, 'wb', $expectedSize, 'Unable to inspect image dimensions.');
        } catch (\Throwable $cause) {
            $this->unlinkFileSilently($tempFile);
            if ($cause instanceof UploadException) {
                throw $cause;
            }

            throw new UploadException('Unable to inspect image dimensions.', 0, $cause);
        }

        return [$tempFile, true];
    }

    /**
     * @throws \RuntimeException
     */
    private function readHeaderBytes(string $filePath, int $length): ?string
    {
        $length = max(1, $length);
        $stream = $this->storageReadStream($filePath);

        try {
            $bytes = fread($stream, $length);
        } finally {
            fclose($stream);
        }

        return is_string($bytes) ? $bytes : null;
    }

    private function runSilently(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @throws UploadException
     * @throws \Throwable
     */
    private function scanForMalware(string $filePath, string $extension, int $expectedSize): void
    {
        if ($this->malwareScanMode === MalwareScanMode::OFF) {
            return;
        }

        if ($this->malwareScanner === null) {
            if ($this->malwareScanMode === MalwareScanMode::REQUIRED) {
                throw new UploadException('Malware scanner is required but not configured.');
            }

            return;
        }

        [$scanPath, $scanDirectory] = $this->materializeMalwareScanInput($filePath, $expectedSize);

        try {
            $request = new MalwareScanRequest(
                localPath: $scanPath,
                extension: $this->normalizeExtension($extension),
            );
            if ($request->size !== $expectedSize || $this->storageSize($filePath) !== $expectedSize) {
                throw new UploadException('Upload changed during malware scan preparation.');
            }

            $digestBeforeScan = $this->malwareScanDigest($scanPath);

            $verdict = $this->performMalwareScan($this->malwareScanner, $request);

            clearstatcache(true, $scanPath);
            if (is_link($scanPath) || !is_file($scanPath)) {
                throw new UploadException('Malware scanner modified scan input.');
            }

            $sizeAfterScan = filesize($scanPath);
            $digestAfterScan = $this->malwareScanDigest($scanPath);
            if (
                !is_int($sizeAfterScan)
                || $sizeAfterScan !== $request->size
                || !hash_equals($digestBeforeScan, $digestAfterScan)
            ) {
                throw new UploadException('Malware scanner modified scan input.');
            }
            if ($this->storageSize($filePath) !== $expectedSize) {
                throw new UploadException('Upload changed during malware scanning.');
            }
            if ($verdict !== MalwareScanVerdict::CLEAN) {
                throw new UploadException('Malware scan rejected the upload.');
            }
        } finally {
            $this->cleanupMalwareScanInput($scanPath, $scanDirectory);
        }
    }

    private function unlinkFileSilently(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $this->runSilently(static fn(): bool => unlink($path));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \RuntimeException
     */
    private function validateContentTypeIntegrity(string $filePath, string $fileType, string $extension): void
    {
        if (!$this->strictContentTypeValidation) {
            return;
        }

        $normalizedExtension = $this->normalizeExtension($extension);
        if ($normalizedExtension === '') {
            return;
        }

        $this->validateMimeTypeMatchesExtension($fileType, $normalizedExtension);
        $this->validateMagicSignatureForExtension($filePath, $normalizedExtension);
    }

    /**
     * @throws UploadException
     */
    private function validateDirectoryPath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new UploadException('Invalid upload directory path.');
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $file
     * @return array{error: int, size: int, tmp_name: string, name: string}
     * @throws UploadException
     * @throws FileSizeExceededException
     */
    private function validateFile(array $file): array
    {
        $error = $file['error'] ?? null;
        if (!is_int($error)) {
            throw new UploadException('Invalid file upload parameters.');
        }

        switch ($error) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                throw new UploadException('No file sent.');
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new FileSizeExceededException('Exceeded file size limit.');
            default:
                throw new UploadException('Unknown errors.');
        }

        $size = $file['size'] ?? null;
        $tmpName = $file['tmp_name'] ?? null;
        $name = $file['name'] ?? null;
        if ((!is_int($size) && !is_string($size)) || !is_string($tmpName) || !is_string($name)) {
            throw new UploadException('Invalid file upload parameters.');
        }

        $normalizedSize = $this->normalizeUploadSize($size);
        $this->validateFileSize($normalizedSize);

        return [
            'error' => $error,
            'size' => $normalizedSize,
            'tmp_name' => $tmpName,
            'name' => $name,
        ];
    }

    /**
     * @throws UploadException
     */
    private function validateFileExtension(string $extension): void
    {
        $normalized = $this->normalizeExtension($extension);
        $error = ExtensionPolicy::validate($normalized, $this->allowedExtensions, $this->blockedExtensions);
        if ($error === null) {
            return;
        }

        throw new UploadException(ExtensionPolicy::messageFor(
            $error,
            'File extension is required.',
            'Blocked file extension.',
            'File extension is not allowed.',
        ));
    }

    /**
     * Validate file size.
     *
     * @throws FileSizeExceededException
     */
    private function validateFileSize(int $size): void
    {
        if ($size > $this->maxFileSize) {
            throw new FileSizeExceededException('Exceeded file size limit.');
        }
    }

    /**
     * Validate the file type.
     *
     * @throws UploadException
     */
    private function validateFileType(string $fileType): void
    {
        if ($this->allowedFileTypes === []) {
            return;
        }
        if (!in_array($fileType, $this->allowedFileTypes, true)) {
            throw new UploadException('Invalid file format.');
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException|\Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Throwable
     */
    private function validateFinalizedUpload(string $destination): void
    {
        $extension = pathinfo($destination, PATHINFO_EXTENSION);
        $this->validateUploadedPayload($destination, $extension);
    }

    /**
     * Validate image dimensions.
     *
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function validateImageDimensions(string $filePath, int $expectedSize): void
    {
        [$pathForInspection, $cleanup] = $this->prepareImagePathForInspection($filePath, $expectedSize);

        try {
            $dimensions = getimagesize($pathForInspection);
        } finally {
            if ($cleanup && is_file($pathForInspection)) {
                $this->unlinkFileSilently($pathForInspection);
            }
        }

        if ($dimensions === false) {
            throw new UploadException('Unable to inspect image dimensions.');
        }

        [$width, $height] = $dimensions;
        if ($this->maxImageWidth > 0 && $width > $this->maxImageWidth) {
            throw new UploadException('Image width exceeds the maximum allowed.');
        }
        if ($this->maxImageHeight > 0 && $height > $this->maxImageHeight) {
            throw new UploadException('Image height exceeds the maximum allowed.');
        }
    }

    /**
     * @throws UploadException
     * @throws \RuntimeException
     */
    private function validateMagicSignatureForExtension(string $filePath, string $extension): void
    {
        $header = $this->readHeaderBytes($filePath, 16);
        if ($header === null) {
            throw new UploadException('Unable to inspect file signature.');
        }

        $matchesSignature = match ($extension) {
            'jpg', 'jpeg' => str_starts_with($header, "\xFF\xD8\xFF"),
            'png' => str_starts_with($header, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a'),
            'webp' => str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WEBP',
            'pdf' => str_starts_with($header, '%PDF-'),
            'zip', 'docx' => str_starts_with($header, "PK\x03\x04")
                || str_starts_with($header, "PK\x05\x06")
                || str_starts_with($header, "PK\x07\x08"),
            default => true,
        };

        if (!$matchesSignature) {
            throw new UploadException('File signature does not match extension.');
        }
    }

    /**
     * @throws UploadException
     */
    private function validateMimeTypeMatchesExtension(string $fileType, string $extension): void
    {
        $allowedMimes = match ($extension) {
            'jpg', 'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain', 'application/octet-stream'],
            'csv' => ['text/csv', 'text/plain', 'application/vnd.ms-excel', 'application/octet-stream'],
            'zip' => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
            'doc' => ['application/msword', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'mp4' => ['video/mp4', 'application/octet-stream'],
            'webm' => ['video/webm', 'application/octet-stream'],
            'mov', 'qt' => ['video/quicktime', 'application/octet-stream'],
            default => [],
        };

        if ($allowedMimes === []) {
            return;
        }

        $normalizedMime = strtolower(trim(explode(';', $fileType, 2)[0]));
        if (!in_array($normalizedMime, $allowedMimes, true)) {
            throw new UploadException('File content type does not match extension.');
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException|\Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Throwable
     */
    private function validateUploadedPayload(string $filePath, string $extension): string
    {
        $actualSize = $this->storageSize($filePath);
        $this->validateFileSize($actualSize);
        $this->validateFileExtension($extension);
        $this->scanForMalware($filePath, $extension, $actualSize);

        $fileType = $this->getFileMimeType($filePath);
        $this->validateFileType($fileType);
        $this->validateContentTypeIntegrity($filePath, $fileType, $extension);
        if ($this->isImage($fileType)) {
            $this->validateImageDimensions($filePath, $actualSize);
        }

        return $fileType;
    }
}
