<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Utils;

final class StreamTransferHelper
{
    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function copyLocalFileToPath(string $localSource, string $destination): void
    {
        $stream = fopen($localSource, 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException("Unable to stream local file: {$localSource}");
        }

        try {
            FlysystemHelper::writeStream($destination, $stream);
        } finally {
            /** @psalm-var resource|closed-resource $stream */
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function syncLocalFileToPath(bool $enabled, ?string $localSource, string $destination): bool
    {
        if (!$enabled || !is_string($localSource) || !is_file($localSource)) {
            return false;
        }

        self::copyLocalFileToPath($localSource, $destination);

        return true;
    }

    /**
     * @param callable(\Throwable): \Throwable $exceptionFactory
     * @throws \Throwable
     */
    public static function syncLocalFileToPathOrThrow(
        bool $enabled,
        ?string $localSource,
        string $destination,
        callable $exceptionFactory,
    ): void {
        try {
            if ($enabled && !self::syncLocalFileToPath(true, $localSource, $destination)) {
                throw new \RuntimeException('Required local publication staging file is missing.');
            }
        } catch (\Throwable $cause) {
            throw $exceptionFactory($cause);
        }
    }
}
