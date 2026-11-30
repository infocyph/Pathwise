<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\StreamHandler\Concerns;

use Infocyph\Pathwise\Exceptions\UploadException;
use Infocyph\Pathwise\Security\LocalPathContainment;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;

trait UploadPublicationConcern
{
    /**
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function assertLocalPublicationTarget(string $destination): string
    {
        $root = $this->storageDirectLocalPath($this->uploadDir);
        $target = $this->storageDirectLocalPath($destination);
        if (
            $root === null
            || $target === null
            || !LocalPathContainment::isSameOrDescendant($root, $target)
            || !LocalPathContainment::isSameOrDescendant($root, dirname($target))
        ) {
            throw new UploadException('Upload publication target escaped the configured root.');
        }
        if (is_link($target)) {
            throw new UploadException('Upload publication target cannot be a symbolic link.');
        }

        return $target;
    }

    /**
     * @throws UploadException
     */
    private function assertPublicationStageIntegrity(string $source, string $temporary, int $sourceSize): void
    {
        if ($this->storageSize($temporary) !== $sourceSize || $this->storageSize($source) !== $sourceSize) {
            throw new UploadException('Upload changed during controlled publication.');
        }

        $sourceChecksum = $this->publicationChecksum($source, $sourceSize);
        $temporaryChecksum = $this->publicationChecksum($temporary, $sourceSize);
        if (!hash_equals($sourceChecksum, $temporaryChecksum)) {
            throw new UploadException('Upload changed during controlled publication.');
        }
    }

    /**
     * @throws UploadException
     */
    private function cleanupFailedUploadStage(string $path, \Throwable $failure): void
    {
        try {
            $this->deleteIncomingFile($path);
        } catch (\Throwable) {
            throw new UploadException('Upload failed and owned staging cleanup also failed.', 0, $failure);
        }
    }

    /**
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function commitLocalPublication(
        string $source,
        string $destination,
        string $temporary,
        int $sourceSize,
    ): void {
        clearstatcache(true, $temporary);
        if (
            is_link($temporary)
            || !is_file($temporary)
            || filesize($temporary) !== $sourceSize
            || $this->storageSize($source) !== $sourceSize
        ) {
            throw new UploadException('Upload changed during controlled publication.');
        }

        $target = $this->assertLocalPublicationTarget($destination);
        $this->finalizeLocalPermissions($temporary);
        if (!$this->tryPublishLocalStage($temporary, $target)) {
            throw new UploadException('Unable to atomically publish destination-side upload staging file without replacement.');
        }

        try {
            $this->deleteIncomingFile($source);
        } catch (\Throwable $exception) {
            throw new UploadException('Upload was published but source cleanup failed.', 0, $exception);
        }
    }

    /**
     * @throws UploadException
     * @throws \RuntimeException
     */
    private function copyLocalPublicationStage(string $source, string $temporary, int $sourceSize, bool &$stageOwned): void
    {
        $input = $this->storageReadStream($source);
        $output = null;

        try {
            $output = $this->runSilently(static fn() => fopen($temporary, 'xb'));
            if (!is_resource($output)) {
                throw new UploadException('Unable to create destination-side upload staging file.');
            }
            $stageOwned = true;
            if (!$this->runSilently(static fn(): bool => chmod($temporary, 0600))) {
                throw new UploadException('Unable to secure destination-side upload staging file.');
            }
            $copied = stream_copy_to_stream($input, $output);
            if (!is_int($copied) || $copied !== $sourceSize) {
                throw new UploadException('Upload changed during controlled publication.');
            }
            if (!fflush($output)) {
                throw new UploadException('Unable to flush destination-side upload staging file.');
            }
            if (function_exists('fsync') && !fsync($output)) {
                throw new UploadException('Unable to sync destination-side upload staging file.');
            }
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    /**
     * @throws UploadException
     */
    private function finalizeLocalPermissions(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            throw new UploadException('Upload publication stage is not a regular file.');
        }

        $mode = $this->publishedFileMode();
        if ($mode !== null && !$this->runSilently(static fn(): bool => chmod($path, $mode))) {
            throw new UploadException('Unable to apply restrictive upload permissions.');
        }
    }

    /**
     * @throws UploadException
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToMoveFile
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function moveStoragePath(string $source, string $destination): void
    {
        $sourceResolution = $this->storageResolution($source);
        $destinationResolution = $this->storageResolution($destination);
        if ($sourceResolution === null && $destinationResolution === null) {
            FlysystemHelper::move($source, $destination);

            return;
        }
        if (
            $sourceResolution === null
            || $destinationResolution === null
            || $sourceResolution[0] !== $destinationResolution[0]
        ) {
            throw new UploadException('Controlled publication requires one destination filesystem.');
        }

        $sourceResolution[0]->move($sourceResolution[1], $destinationResolution[1]);
    }

    /**
     * @throws UploadException
     */
    private function publicationChecksum(string $path, int $expectedSize): string
    {
        try {
            $stream = $this->storageReadStream($path);

            try {
                $hash = hash_init('sha256');
                $limit = $expectedSize === PHP_INT_MAX ? -1 : $expectedSize + 1;
                if (hash_update_stream($hash, $stream, $limit) !== $expectedSize || !feof($stream)) {
                    throw new UploadException('Unable to verify complete upload publication content.');
                }

                return hash_final($hash);
            } finally {
                fclose($stream);
            }
        } catch (UploadException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new UploadException('Unable to verify upload publication content.', 0, $exception);
        }
    }

    /**
     * @throws UploadException
     */
    private function publishAdapterUpload(string $source, string $destination): void
    {
        $temporary = $destination . '.pathwise-upload-' . bin2hex(random_bytes(16)) . '.tmp';
        $sourceSize = $this->storageSize($source);
        $copyAttempted = false;
        $stageOwned = false;
        $moveAttempted = false;
        $published = false;

        try {
            if ($this->storageFileExists($destination) || $this->storageFileExists($temporary)) {
                throw new UploadException('Upload publication target already exists.');
            }

            $copyAttempted = true;
            $this->storageCopy($source, $temporary);
            $stageOwned = true;
            $this->assertPublicationStageIntegrity($source, $temporary, $sourceSize);
            if ($this->storageFileExists($destination)) {
                throw new UploadException('Upload publication target already exists.');
            }

            $moveAttempted = true;
            $this->moveStoragePath($temporary, $destination);
            $published = true;
            $this->deleteIncomingFile($source);
        } catch (\Throwable $exception) {
            if ($published) {
                throw new UploadException('Upload was published but source cleanup failed.', 0, $exception);
            }

            $failure = $moveAttempted
                ? new UploadException('Upload publication outcome is uncertain; reconcile the destination before retrying.', 0, $exception)
                : $exception;
            if ($copyAttempted && !$stageOwned) {
                throw new UploadException('Upload staging outcome is uncertain; reconcile the stage before retrying.', 0, $exception);
            }
            if ($stageOwned && !$moveAttempted) {
                $this->cleanupFailedUploadStage($temporary, $failure);
            }
            if ($failure instanceof UploadException) {
                throw $failure;
            }

            throw new UploadException('Failed to publish incoming file.', 0, $failure);
        }
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function publishIncomingFile(string $source, string $destination): void
    {
        $directDestination = $this->storageDirectLocalPath($destination);
        $directRoot = $this->storageDirectLocalPath($this->uploadDir);
        if ($directDestination !== null && $directRoot !== null) {
            $this->publishLocalUpload($source, $destination);

            return;
        }

        $this->publishAdapterUpload($source, $destination);
    }

    /**
     * @throws UploadException
     * @throws \RuntimeException|\InvalidArgumentException
     */
    private function publishLocalUpload(string $source, string $destination): void
    {
        $target = $this->assertLocalPublicationTarget($destination);
        if (file_exists($target) || is_link($target)) {
            throw new UploadException('Upload publication target already exists.');
        }

        $directSource = $this->storageDirectLocalPath($source);
        if (
            $directSource !== null
            && is_file($directSource)
            && !is_link($directSource)
        ) {
            $this->finalizeLocalPermissions($directSource);
            if ($this->tryPublishLocalStage($directSource, $target)) {
                return;
            }
        }

        $sourceSize = $this->storageSize($source);
        $temporary = PathHelper::join(dirname($target), '.pathwise-upload-' . bin2hex(random_bytes(16)) . '.tmp');

        $stageOwned = false;

        try {
            $this->copyLocalPublicationStage($source, $temporary, $sourceSize, $stageOwned);
            $this->commitLocalPublication($source, $destination, $temporary, $sourceSize);
        } finally {
            if ($stageOwned && (is_file($temporary) || is_link($temporary))) {
                $this->runSilently(static fn(): bool => unlink($temporary));
            }
        }
    }

    /**
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function securePublishedDirectory(string $path): void
    {
        $mode = $this->publishedDirectoryMode();
        if ($mode === null) {
            return;
        }

        $directPath = $this->storageDirectLocalPath($path);
        $root = $this->storageDirectLocalPath($this->uploadDir);
        if ($directPath === null || $root === null) {
            return;
        }
        if (!LocalPathContainment::isSameOrDescendant($root, $directPath)) {
            throw new UploadException('Upload directory escaped the configured root.');
        }
        if (is_link($directPath) || !is_dir($directPath)) {
            throw new UploadException('Upload directory is not a regular directory.');
        }
        if (!$this->runSilently(static fn(): bool => chmod($directPath, $mode))) {
            throw new UploadException('Unable to apply restrictive upload directory permissions.');
        }
    }

    /**
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function secureUploadStagingDirectory(string $path): void
    {
        if (!$this->isStrictUntrustedProfile()) {
            return;
        }

        $directPath = $this->storageDirectLocalPath($path);
        if ($directPath !== null && !$this->runSilently(static fn(): bool => chmod($directPath, 0700))) {
            throw new UploadException('Unable to secure upload staging directory.');
        }
    }

    /**
     * @throws UploadException
     * @throws \InvalidArgumentException
     */
    private function secureUploadStagingFile(string $path): void
    {
        if (!$this->isStrictUntrustedProfile()) {
            return;
        }

        $directPath = $this->storageDirectLocalPath($path);
        if ($directPath !== null && !$this->runSilently(static fn(): bool => chmod($directPath, 0600))) {
            throw new UploadException('Unable to secure upload staging file.');
        }
    }

    /**
     * @throws UploadException
     */
    private function tryPublishLocalStage(string $stage, string $target): bool
    {
        if (!$this->runSilently(static fn(): bool => link($stage, $target))) {
            clearstatcache(true, $target);
            if (file_exists($target) || is_link($target)) {
                throw new UploadException('Upload publication target already exists.');
            }

            return false;
        }
        if (!$this->runSilently(static fn(): bool => unlink($stage))) {
            throw new UploadException('Upload was published but source cleanup failed.');
        }

        return true;
    }
}
