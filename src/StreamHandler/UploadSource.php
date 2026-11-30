<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\StreamHandler;

use Infocyph\Pathwise\Exceptions\FileSizeExceededException;
use Infocyph\Pathwise\Exceptions\UploadException;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;

/**
 * Framework-neutral source for one upload payload.
 *
 * Sources can be borrowed/owned paths, caller-owned streams, or framework
 * mover callbacks such as PSR-style UploadedFile::moveTo(). Pathwise always
 * turns them into a local staging file before UploadProcessor consumes them.
 */
final readonly class UploadSource
{
    /**
     * @param \Closure(string, ?int): void $materializer
     *
     * @throws UploadException
     */
    private function __construct(
        public string $clientFilename,
        public ?int $size,
        public ?string $clientMediaType,
        public int $error,
        private \Closure $materializer,
    ) {
        if ($clientFilename === '' || str_contains($clientFilename, "\0")) {
            throw new UploadException('Invalid upload client filename.');
        }
        if ($size !== null && $size < 0) {
            throw new UploadException('Invalid upload size metadata.');
        }
    }

    /**
     * Create a source backed by a framework/application mover.
     *
     * The mover receives a Pathwise-owned local target path and should place
     * the payload there before returning.
     *
     * @param callable(string): void $mover
     *
     * @throws UploadException
     */
    public static function fromMover(
        callable $mover,
        string $clientFilename,
        ?int $size = null,
        ?string $clientMediaType = null,
        int $error = UPLOAD_ERR_OK,
    ): self {
        return new self(
            $clientFilename,
            $size,
            $clientMediaType,
            $error,
            static function (string $target, ?int $maxBytes) use ($mover): void {
                // Arbitrary host movers own their own streaming/quota enforcement.
                unset($maxBytes);
                $mover($target);
            },
        );
    }

    /**
     * Create a source backed by a Pathwise-readable path.
     *
     * Borrowed paths are copied and remain untouched. Owned paths are consumed
     * after a successful staging copy and are therefore deleted even when later
     * upload validation fails.
     *
     * @throws UploadException
     */
    public static function fromPath(
        string $path,
        ?string $clientFilename = null,
        ?int $size = null,
        ?string $clientMediaType = null,
        int $error = UPLOAD_ERR_OK,
        bool $owned = false,
    ): self {
        if ($path === '' || str_contains($path, "\0")) {
            throw new UploadException('Invalid upload source path.');
        }

        $resolvedFilename = $clientFilename ?? basename(str_replace('\\', '/', $path));

        return new self(
            $resolvedFilename,
            $size,
            $clientMediaType,
            $error,
            static function (string $target, ?int $maxBytes) use ($path, $owned): void {
                try {
                    $input = FlysystemHelper::readStream($path);
                    if (!is_resource($input)) {
                        throw new UploadException('Unable to read upload path stream.');
                    }

                    try {
                        self::copyStreamToTarget($input, $target, $maxBytes);
                    } finally {
                        fclose($input);
                    }
                    if ($owned) {
                        FlysystemHelper::delete($path);
                    }
                } catch (FileSizeExceededException $exception) {
                    throw $exception;
                } catch (\Throwable $exception) {
                    throw new UploadException('Unable to materialize upload path.', 0, $exception);
                }
            },
        );
    }

    /**
     * Create a source backed by a caller-owned readable stream.
     *
     * Pathwise reads from the stream's current position and never closes it.
     *
     *
     * @throws UploadException
     */
    public static function fromStream(
        mixed $stream,
        string $clientFilename,
        ?int $size = null,
        ?string $clientMediaType = null,
        int $error = UPLOAD_ERR_OK,
    ): self {
        if (!is_resource($stream)) {
            throw new UploadException('Upload source stream must be a resource.');
        }

        return new self(
            $clientFilename,
            $size,
            $clientMediaType,
            $error,
            static function (string $target, ?int $maxBytes) use ($stream): void {
                self::copyStreamToTarget($stream, $target, $maxBytes);
            },
        );
    }

    /**
     * @throws FileSizeExceededException|UploadException
     */
    public function materialize(?string $preferredTempDirectory = null, ?int $maxBytes = null): UploadMaterialization
    {
        self::assertWithinMaterializationLimit($maxBytes, $this->size);

        $root = self::materializationRoot($preferredTempDirectory);
        $directory = self::allocateStagingDirectory($root);
        $target = PathHelper::join($directory, 'payload');

        try {
            ($this->materializer)($target, $maxBytes);
            if (is_link($target) || !is_file($target)) {
                throw new UploadException('Upload source did not produce a regular staging file.');
            }
            self::secureStagingFile($target);

            clearstatcache(true, $target);
            $size = filesize($target);
            self::assertWithinMaterializationLimit($maxBytes, is_int($size) ? $size : null);
            $sha256 = hash_file('sha256', $target);
            if (!is_int($size) || !is_string($sha256)) {
                throw new UploadException('Unable to determine materialized upload identity.');
            }

            return new UploadMaterialization(
                path: $target,
                size: $size,
                clientFilename: $this->clientFilename,
                clientMediaType: $this->clientMediaType,
                error: $this->error,
                sha256: $sha256,
                cleanupDirectory: $directory,
            );
        } catch (\Throwable $exception) {
            self::unlinkSilently($target);
            self::removeDirectorySilently($directory);

            if ($exception instanceof UploadException || $exception instanceof FileSizeExceededException) {
                throw $exception;
            }

            throw new UploadException('Unable to materialize upload source.', 0, $exception);
        }
    }

    /**
     * @throws UploadException
     */
    private static function allocateStagingDirectory(string $root): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $directory = PathHelper::join($root, 'pathwise-upload-' . bin2hex(random_bytes(16)));
            if (self::runSilently(static fn(): bool => mkdir($directory, 0700))) {
                return $directory;
            }
        }

        throw new UploadException('Unable to allocate upload staging directory.');
    }

    /**
     * @throws UploadException|FileSizeExceededException
     */
    private static function assertWithinMaterializationLimit(?int $maxBytes, ?int $actualSize): void
    {
        if ($maxBytes === null) {
            return;
        }
        if ($maxBytes < 0) {
            throw new UploadException('Materialization byte limit must be non-negative.');
        }
        if ($actualSize !== null && $actualSize > $maxBytes) {
            throw new FileSizeExceededException('Exceeded file size limit.');
        }
    }

    /**
     * @throws UploadException|FileSizeExceededException
     */
    private static function copyStreamToTarget(mixed $stream, string $target, ?int $maxBytes): void
    {
        if (!is_resource($stream)) {
            throw new UploadException('Upload source stream is no longer readable.');
        }

        $output = fopen($target, 'xb');
        if (!is_resource($output)) {
            throw new UploadException('Unable to create upload staging file.');
        }

        try {
            $length = $maxBytes === null || $maxBytes === PHP_INT_MAX ? -1 : $maxBytes + 1;
            $copied = stream_copy_to_stream($stream, $output, $length);
            if (!is_int($copied)) {
                throw new UploadException('Unable to copy upload source stream.');
            }
            if ($maxBytes !== null && $copied > $maxBytes) {
                throw new FileSizeExceededException('Exceeded file size limit.');
            }
        } finally {
            fclose($output);
        }
    }

    /**
     * @throws UploadException
     */
    private static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new UploadException('Unable to create upload staging directory.');
        }
    }

    /**
     * @throws UploadException
     */
    private static function materializationRoot(?string $preferred): string
    {
        if ($preferred === null || trim($preferred) === '') {
            return self::systemTempDirectory();
        }

        $normalized = PathHelper::normalize($preferred);
        if (
            PathHelper::hasScheme($normalized)
            || (FlysystemHelper::hasDefaultFilesystem() && !PathHelper::isAbsolute($normalized))
        ) {
            return self::systemTempDirectory();
        }

        $directory = PathHelper::toAbsolutePath($normalized);
        self::ensureDirectory($directory);

        return $directory;
    }

    private static function removeDirectorySilently(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        self::runSilently(static fn(): bool => rmdir($directory));
    }

    private static function runSilently(callable $operation): mixed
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
     */
    private static function secureStagingFile(string $path): void
    {
        if (!self::runSilently(static fn(): bool => chmod($path, 0600))) {
            throw new UploadException('Unable to secure upload staging file.');
        }
    }

    /**
     * @throws UploadException
     */
    private static function systemTempDirectory(): string
    {
        $directory = PathHelper::toAbsolutePath(sys_get_temp_dir());
        self::ensureDirectory($directory);

        return $directory;
    }

    private static function unlinkSilently(string $path): void
    {
        if (!is_file($path) && !is_link($path)) {
            return;
        }

        self::runSilently(static fn(): bool => unlink($path));
    }
}
