<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\StreamHandler\Concerns;

use Infocyph\Pathwise\Exceptions\FileSizeExceededException;
use Infocyph\Pathwise\Exceptions\UploadException;
use Infocyph\Pathwise\Utils\PathHelper;

/**
 * @phpstan-type UploadInput array{
 *     error: int,
 *     size: int|numeric-string,
 *     tmp_name: string,
 *     name: string
 * }
 * @phpstan-type ChunkManifest array{
 *     uploadId: string,
 *     originalFilename: string,
 *     totalChunks: int,
 *     createdAt: int
 * }
 */
trait UploadProcessorChunkConcern
{
    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \RuntimeException
     */
    private function appendChunkToStream(string $chunkPath, mixed $output, int $index, ?int $remaining): int
    {
        if (!is_resource($output)) {
            throw new UploadException("Invalid merge stream for chunk index {$index}.");
        }

        $input = $this->storageReadStream($chunkPath);

        try {
            $length = $remaining === null || $remaining === PHP_INT_MAX ? -1 : $remaining + 1;
            $copied = stream_copy_to_stream($input, $output, $length);
            if (!is_int($copied)) {
                throw new UploadException("Unable to merge chunk at index {$index}.");
            }
            if ($remaining !== null && $copied > $remaining) {
                throw new FileSizeExceededException('Exceeded file size limit.');
            }

            return $copied;
        } finally {
            fclose($input);
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     */
    private function assertChunkAggregateSize(
        string $chunkDirectory,
        int $totalChunks,
        ?int $replacingIndex = null,
        int $replacementBytes = 0,
    ): void {
        if ($this->maxFileSize <= 0) {
            return;
        }

        $remaining = $this->maxFileSize - $replacementBytes;
        if ($remaining < 0) {
            throw new FileSizeExceededException('Exceeded file size limit.');
        }

        for ($index = 0; $index < $totalChunks; $index++) {
            if ($index === $replacingIndex) {
                continue;
            }
            $path = PathHelper::join($chunkDirectory, sprintf('chunk_%06d.part', $index));
            if (!$this->storageFileExists($path)) {
                continue;
            }
            $size = $this->storageSize($path);
            if ($size < 0 || $size > $remaining) {
                throw new FileSizeExceededException('Exceeded file size limit.');
            }
            $remaining -= $size;
        }
    }

    /**
     * @param ChunkManifest $manifest
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     */
    private function assertChunkManifestIdentity(
        array $manifest,
        string $uploadId,
        string $originalFilename,
        int $totalChunks,
    ): void {
        if (
            $manifest['uploadId'] !== $uploadId
            || $manifest['originalFilename'] !== $originalFilename
            || $manifest['totalChunks'] !== $totalChunks
        ) {
            throw new UploadException('Chunk upload metadata does not match the existing session.');
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\League\Flysystem\UnableToDeleteFile|\League\Flysystem\UnableToDeleteDirectory
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function cleanupChunkUploadArtifacts(string $uploadId, string $chunkDirectory): void
    {
        $manifestPath = $this->getChunkManifestPath($uploadId);
        if ($this->storageFileExists($manifestPath)) {
            $this->storageDelete($manifestPath);
        }
        if ($this->storageDirectoryExists($chunkDirectory)) {
            $this->storageDeleteDirectory($chunkDirectory);
        }
    }

    private function getChunkDirectory(string $uploadId): string
    {
        $safeUploadId = preg_replace('/[^A-Za-z0-9_\-]/', '', $uploadId);
        if ($safeUploadId === null || $safeUploadId === '' || $safeUploadId === '0') {
            $safeUploadId = 'upload';
        }
        $baseTemp = $this->tempDir === null || $this->tempDir === '' || $this->tempDir === '0'
            ? sys_get_temp_dir()
            : rtrim($this->tempDir, '/\\');

        return PathHelper::join($baseTemp, 'pathwise_chunks', $safeUploadId);
    }

    private function getChunkManifestPath(string $uploadId): string
    {
        return PathHelper::join($this->getChunkDirectory($uploadId), 'manifest.json');
    }

    /**
     * @return ChunkManifest|null
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     */
    private function loadChunkManifest(string $uploadId): ?array
    {
        $path = $this->getChunkManifestPath($uploadId);
        if (!$this->storageFileExists($path)) {
            return null;
        }

        $content = $this->storageRead($path);

        $manifest = json_decode($content, true);
        if (!is_array($manifest)) {
            throw new UploadException('Invalid chunk manifest.');
        }

        $originalFilename = $manifest['originalFilename'] ?? null;
        $storedUploadId = $manifest['uploadId'] ?? null;
        $createdAt = $manifest['createdAt'] ?? null;
        $totalChunks = $manifest['totalChunks'] ?? null;

        if (!is_string($originalFilename) || !is_string($storedUploadId) || $storedUploadId !== $uploadId) {
            throw new UploadException('Invalid chunk manifest.');
        }

        if (!is_int($createdAt) || $createdAt < 0) {
            throw new UploadException('Invalid chunk manifest.');
        }

        if (!is_int($totalChunks) || $totalChunks < 1) {
            throw new UploadException('Invalid chunk manifest.');
        }

        return [
            'uploadId' => $storedUploadId,
            'originalFilename' => $originalFilename,
            'totalChunks' => $totalChunks,
            'createdAt' => $createdAt,
        ];
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException|\InvalidArgumentException|\League\Flysystem\FilesystemException|\League\Flysystem\UnableToWriteFile
     * @throws \LogicException|\Throwable|\RuntimeException
     */
    private function mergeChunksToDestination(string $chunkDirectory, int $totalChunks, string $destination): void
    {
        $output = fopen('php://temp', 'rb+');
        if ($output === false) {
            throw new UploadException('Failed to create destination file for chunk merge.');
        }

        try {
            $remaining = $this->maxFileSize > 0 ? $this->maxFileSize : null;
            for ($i = 0; $i < $totalChunks; $i++) {
                $this->checkpointRunwire();
                $chunkPath = $this->resolveChunkPath($chunkDirectory, $i);
                $copied = $this->appendChunkToStream($chunkPath, $output, $i, $remaining);
                if ($remaining !== null) {
                    $remaining -= $copied;
                }
            }

            rewind($output);
            $this->checkpointRunwire();
            $this->storageWriteStream($destination, $output);
            $this->secureUploadStagingFile($destination);
        } finally {
            /** @psalm-var resource|closed-resource $output */
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    /** @return array<int|string, string> */
    private function receivedChunkMap(string $chunkDirectory, int $totalChunks): array
    {
        $received = [];
        for ($index = 0; $index < $totalChunks; $index++) {
            $name = sprintf('chunk_%06d.part', $index);
            if ($this->storageFileExists(PathHelper::join($chunkDirectory, $name))) {
                $received[(string) $index] = $name;
            }
        }

        return $received;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     */
    private function resolveChunkPath(string $chunkDirectory, int $index): string
    {
        $chunkPath = PathHelper::join($chunkDirectory, sprintf('chunk_%06d.part', $index));
        if (!$this->storageFileExists($chunkPath)) {
            throw new UploadException("Missing chunk file for index {$index}.");
        }

        return $chunkPath;
    }

    /**
     * @return array{0: ChunkManifest, 1: int}
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     */
    private function resolveCompleteChunkState(string $uploadId): array
    {
        $manifest = $this->loadChunkManifest($uploadId);
        if ($manifest === null) {
            throw new UploadException("Upload session not found: {$uploadId}");
        }

        $totalChunks = $manifest['totalChunks'];
        $chunkDirectory = $this->getChunkDirectory($uploadId);
        $received = $this->receivedChunkMap($chunkDirectory, $totalChunks);
        if ($totalChunks < 1 || count($received) !== $totalChunks) {
            throw new UploadException('Upload is not complete.');
        }
        if ($this->maxChunkCount > 0 && $totalChunks > $this->maxChunkCount) {
            throw new UploadException('Total chunks exceed configured limit.');
        }
        $this->assertChunkAggregateSize($chunkDirectory, $totalChunks);

        return [$manifest, $totalChunks];
    }

    /**
     * @param ChunkManifest $manifest
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \League\Flysystem\FilesystemException|\League\Flysystem\UnableToWriteFile
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function saveChunkManifest(string $uploadId, array $manifest): void
    {
        $path = $this->getChunkManifestPath($uploadId);
        $this->secureUploadStagingDirectory($this->getChunkDirectory($uploadId));

        try {
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        } catch (\JsonException $cause) {
            throw new UploadException('Failed to persist chunk manifest.', 0, $cause);
        }

        $this->storageWrite($path, $json);
        $this->secureUploadStagingFile($path);
    }

    /**
     * @param UploadInput $chunkFile
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException|\Infocyph\Pathwise\Exceptions\FileSizeExceededException
     */
    private function validateChunkLimits(array $chunkFile, int $totalChunks): void
    {
        $this->assertStrictChunkLimitsConfigured();

        if ($this->maxChunkCount > 0 && $totalChunks > $this->maxChunkCount) {
            throw new UploadException('Total chunks exceed configured limit.');
        }

        $chunkSize = $this->normalizeUploadSize($chunkFile['size']);
        if ($this->maxChunkSize > 0 && $chunkSize > $this->maxChunkSize) {
            throw new FileSizeExceededException('Chunk exceeds configured size limit.');
        }
    }

    /**
     * @param UploadInput $chunkFile
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     */
    private function validateChunkUploadRequest(array $chunkFile, string $uploadId, int $chunkIndex, int $totalChunks, string $originalFilename): void
    {
        $this->validateUploadId($uploadId);

        if ($chunkIndex < 0 || $totalChunks < 1 || $chunkIndex >= $totalChunks) {
            throw new UploadException('Invalid chunk metadata.');
        }

        $this->validateChunkLimits($chunkFile, $totalChunks);
        $this->validateFileExtension(pathinfo($originalFilename, PATHINFO_EXTENSION));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     */
    private function validateUploadId(string $uploadId): void
    {
        if ($uploadId === '' || strlen($uploadId) > 128 || preg_match('/^[A-Za-z0-9_-]+$/', $uploadId) !== 1) {
            throw new UploadException('Invalid upload session id.');
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     *
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \InvalidArgumentException
     */
    private function withChunkSessionLock(string $uploadId, callable $operation): mixed
    {
        $chunkDirectory = $this->getChunkDirectory($uploadId);
        if (!$this->storageIsLocalPath($chunkDirectory)) {
            return $operation();
        }

        $lockDirectory = dirname($this->storageDirectLocalPath($chunkDirectory) ?? $chunkDirectory);
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0700, true) && !is_dir($lockDirectory)) {
            throw new UploadException('Unable to create chunk lock directory.');
        }
        $lock = fopen(PathHelper::join($lockDirectory, ".{$uploadId}.lock"), 'c+b');
        if (!is_resource($lock) || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            throw new UploadException('Unable to lock chunk upload session.');
        }

        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
