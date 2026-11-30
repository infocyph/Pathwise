<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Indexing;

use Infocyph\Pathwise\Exceptions\FileAccessException;
use Infocyph\Pathwise\Results\DeduplicationResult;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\FlysystemPathResolver;
use Infocyph\Pathwise\Utils\LocalFileIterator;
use Infocyph\Pathwise\Utils\PathHelper;

final class ChecksumIndexer
{
    /**
     * @return array<string, list<string>>
     *
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|FileAccessException
     * @throws \RuntimeException
     */
    public static function buildIndex(string $directory, string $algorithm = 'sha256'): array
    {
        $index = [];
        foreach (self::iterate($directory, $algorithm) as $entry) {
            $index[$entry['checksum']][] = $entry['path'];
        }

        ksort($index);

        return $index;
    }

    /**
     * @throws FileAccessException
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException
     * @throws \RuntimeException
     */
    public static function deduplicateWithHardLinks(
        string $directory,
        string $algorithm = 'sha256',
    ): DeduplicationResult {
        $duplicates = self::findDuplicates($directory, $algorithm);
        $linked = [];
        $skipped = [];

        foreach ($duplicates as $paths) {
            self::deduplicateGroup($paths, $linked, $skipped);
        }

        return new DeduplicationResult($linked, $skipped);
    }

    /**
     * @return array<string, list<string>>
     *
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|FileAccessException
     * @throws \RuntimeException
     */
    public static function findDuplicates(string $directory, string $algorithm = 'sha256'): array
    {
        $index = self::buildIndex($directory, $algorithm);

        return array_filter($index, static fn(array $paths): bool => count($paths) > 1);
    }

    /**
     * Stream checksum/path pairs without retaining a complete index in memory.
     *
     * SHA-256 remains the default because this API is also used for integrity-oriented
     * workflows; callers that only need a faster non-security fingerprint may select
     * another algorithm explicitly.
     *
     * @return \Generator<int, array{checksum: string, path: string}>
     *
     * @throws \InvalidArgumentException|\League\Flysystem\FilesystemException|FileAccessException
     * @throws \RuntimeException
     */
    public static function iterate(string $directory, string $algorithm = 'sha256'): \Generator
    {
        $directory = PathHelper::normalize($directory);
        if (!in_array($algorithm, hash_algos(), true)) {
            throw new \InvalidArgumentException("Unsupported checksum algorithm: {$algorithm}.");
        }
        if (!FlysystemHelper::directoryExists($directory)) {
            throw new FileAccessException("Checksum index directory does not exist: {$directory}.");
        }

        foreach (self::iterFiles($directory) as $path) {
            $hash = self::hashPath($path, $algorithm);
            if (!is_string($hash)) {
                throw new FileAccessException("Unable to calculate checksum for: {$path}.");
            }

            yield ['checksum' => $hash, 'path' => $path];
        }
    }

    /**
     * @param false|resource $stream
     */
    private static function closeIfResource(mixed $stream): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    /**
     * @param list<string> $paths
     * @param list<string> $linked
     * @param list<string> $skipped
     *
     * @throws FileAccessException
     */
    private static function deduplicateGroup(array $paths, array &$linked, array &$skipped): void
    {
        $canonical = array_shift($paths);
        if (!is_string($canonical) || !self::isLocalFile($canonical)) {
            array_push($skipped, ...$paths);

            return;
        }

        foreach ($paths as $path) {
            self::deduplicatePath($canonical, $path, $linked, $skipped);
        }
    }

    /**
     * @param list<string> $linked
     * @param list<string> $skipped
     *
     * @throws FileAccessException
     */
    private static function deduplicatePath(string $canonical, string $path, array &$linked, array &$skipped): void
    {
        if (!self::isLocalFile($path)) {
            $skipped[] = $path;

            return;
        }

        $temporary = self::temporarySiblingPath($path);
        if ($temporary === null || !self::runSilently(static fn(): bool => rename($path, $temporary))) {
            $skipped[] = $path;

            return;
        }

        if (
            self::isLocalFile($canonical)
            && self::isLocalFile($temporary)
            && !file_exists($path)
            && !is_link($path)
            && self::filesAreIdentical($canonical, $temporary)
            && self::isLocalFile($canonical)
            && self::isLocalFile($temporary)
            && self::runSilently(static fn(): bool => link($canonical, $path))
        ) {
            self::unlinkSilently($temporary);
            $linked[] = $path;

            return;
        }
        if (!self::runSilently(static fn(): bool => rename($temporary, $path))) {
            throw new FileAccessException(
                "Unable to restore deduplication target '{$path}'; recovery copy remains at '{$temporary}'.",
            );
        }
        $skipped[] = $path;
    }

    private static function filesAreIdentical(string $firstPath, string $secondPath): bool
    {
        $firstSize = filesize($firstPath);
        $secondSize = filesize($secondPath);
        if (!is_int($firstSize) || !is_int($secondSize) || $firstSize !== $secondSize) {
            return false;
        }

        $first = fopen($firstPath, 'rb');
        $second = fopen($secondPath, 'rb');
        if (!is_resource($first) || !is_resource($second)) {
            self::closeIfResource($first);
            self::closeIfResource($second);

            return false;
        }

        try {
            while (!feof($first) && !feof($second)) {
                $firstChunk = fread($first, 65536);
                $secondChunk = fread($second, 65536);
                if (!is_string($firstChunk) || !is_string($secondChunk) || $firstChunk !== $secondChunk) {
                    return false;
                }
            }

            return feof($first) && feof($second);
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private static function hashPath(string $path, string $algorithm): ?string
    {
        if (self::isLocalFile($path)) {
            $hash = hash_file($algorithm, $path);

            return is_string($hash) ? $hash : null;
        }

        $stream = FlysystemHelper::readStream($path);
        if (!is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init($algorithm);
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    /** @phpstan-impure */
    private static function isLocalFile(string $path): bool
    {
        return !PathHelper::hasScheme($path) && !is_link($path) && is_file($path);
    }

    /**
     * @return \Generator<int, string>
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private static function iterFiles(string $directory): \Generator
    {
        if (PathHelper::hasScheme($directory) || (FlysystemHelper::hasDefaultFilesystem() && !PathHelper::isAbsolute($directory))) {
            yield from self::iterFilesViaFlysystem($directory);

            return;
        }

        yield from self::iterFilesLocal($directory);
    }

    /** @return \Generator<int, string> */
    private static function iterFilesLocal(string $directory): \Generator
    {
        foreach (LocalFileIterator::files($directory) as $item) {
            yield $item->getPathname();
        }
    }

    /**
     * @return \Generator<int, string>
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private static function iterFilesViaFlysystem(string $directory): \Generator
    {
        $base = FlysystemPathResolver::resolveDirectoryBase($directory);

        foreach (FlysystemHelper::listContentsListing($directory, true) as $item) {
            $relative = FlysystemPathResolver::relativePathFromItem($item, $base, 'file');
            if ($relative !== null) {
                yield PathHelper::join($directory, $relative);
            }
        }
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

    private static function temporarySiblingPath(string $path): ?string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $temporaryPath = $path . '.pathwise_' . bin2hex(random_bytes(16));
            if (!file_exists($temporaryPath)) {
                return $temporaryPath;
            }
        }

        return null;
    }

    private static function unlinkSilently(string $path): void
    {
        if (is_file($path)) {
            self::runSilently(static fn(): bool => unlink($path));
        }
    }
}
