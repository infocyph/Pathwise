<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\FileManager\Concerns;

use Infocyph\Pathwise\Exceptions\CompressionException;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\FlysystemPathResolver;
use Infocyph\Pathwise\Utils\PathHelper;
use Infocyph\Pathwise\Utils\StreamTransferHelper;

trait FsConcern
{
    /**
     * @throws \Infocyph\Pathwise\Exceptions\CompressionException
     */
    private function doCopyFlysystemFileToLocal(string $sourcePath, string $localTarget): void
    {
        $this->doEnsureLocalDirectoryExists(dirname($localTarget));

        try {
            FlysystemHelper::copy($sourcePath, $localTarget);
        } catch (\Throwable $cause) {
            throw new CompressionException("Unable to read source path: {$sourcePath}", 0, $cause);
        }
    }

    private function doEnsureLocalDirectoryExists(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        $this->doRunSilently(static fn(): bool => mkdir($path, 0755, true));
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function doLoadIgnorePatterns(string $source): void
    {
        $this->ignorePatterns = [];

        if (!is_dir($source)) {
            return;
        }

        foreach ($this->ignoreFileNames as $fileName) {
            $ignoreFilePath = PathHelper::join($source, $fileName);
            if (!FlysystemHelper::fileExists($ignoreFilePath)) {
                continue;
            }

            $lines = preg_split('/\R/', FlysystemHelper::read($ignoreFilePath)) ?: [];
            foreach ($lines as $line) {
                $pattern = trim($line);
                if ($pattern === '' || str_starts_with($pattern, '#')) {
                    continue;
                }
                $this->ignorePatterns[] = str_replace('\\', '/', ltrim($pattern, './'));
            }
        }
    }

    /**
     * @throws \League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\CompressionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function doLocalizeCompressionSource(string $source, ?string &$cleanupPath = null): string
    {
        $normalizedSource = PathHelper::normalize($source);
        $cleanupPath = null;

        if (!PathHelper::hasScheme($normalizedSource) && (is_file($normalizedSource) || is_dir($normalizedSource))) {
            return $normalizedSource;
        }

        if (FlysystemHelper::fileExists($normalizedSource)) {
            $cleanupPath = $this->doLocalizeRemoteFileSource($normalizedSource, $source);

            return $cleanupPath;
        }

        if (FlysystemHelper::directoryExists($normalizedSource)) {
            $cleanupPath = $this->doLocalizeRemoteDirectorySource($normalizedSource, $source);

            return $cleanupPath;
        }

        throw new CompressionException("Source path does not exist: {$source}");
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\CompressionException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function doLocalizeRemoteDirectorySource(string $normalizedSource, string $originalSource): string
    {
        $tempDir = PathHelper::createTempDirectory('pathwise_src_dir_');
        if (!is_string($tempDir)) {
            throw new CompressionException("Unable to localize source path: {$originalSource}");
        }

        $cleanupPath = PathHelper::normalize($tempDir);
        $this->doMaterializeDirectoryToLocal($normalizedSource, $cleanupPath);

        return $cleanupPath;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\CompressionException
     */
    private function doLocalizeRemoteFileSource(string $normalizedSource, string $originalSource): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'pathwise_src_');
        if ($tempFile === false) {
            throw new CompressionException("Unable to localize source path: {$originalSource}");
        }

        try {
            $this->doCopyFlysystemFileToLocal($normalizedSource, $tempFile);
        } catch (\Throwable $cause) {
            $this->doUnlinkFileSilently($tempFile);

            throw new CompressionException("Unable to localize source path: {$originalSource}", 0, $cause);
        }

        return PathHelper::normalize($tempFile);
    }

    /** @param list<string> $patterns */
    private function doMatchesAnyPattern(array $patterns, string $relativePath): bool
    {
        return array_any($patterns, fn($pattern) => fnmatch($pattern, $relativePath));
    }

    /**
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Pathwise\Exceptions\CompressionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function doMaterializeDirectoryToLocal(string $sourcePath, string $localDirectory): void
    {
        $base = $this->doResolveMaterializationBase($sourcePath);

        foreach (FlysystemHelper::listContentsListing($sourcePath, true) as $item) {
            $relative = $this->doResolveMaterializedRelativePath($item, $base);
            if ($relative === null) {
                continue;
            }

            $localTarget = PathHelper::join($localDirectory, $relative);
            if ($item->isDir()) {
                $this->doEnsureLocalDirectoryExists($localTarget);

                continue;
            }

            $resolvedPath = PathHelper::join($sourcePath, $relative);
            $this->doCopyFlysystemFileToLocal($resolvedPath, $localTarget);
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function doResolveMaterializationBase(string $sourcePath): string
    {
        return FlysystemPathResolver::resolveDirectoryBase($sourcePath);
    }

    private function doResolveMaterializedRelativePath(mixed $item, string $base): ?string
    {
        return FlysystemPathResolver::relativePathFromItem($item, $base);
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\CompressionException
     */
    private function doResolveWorkingZipPath(bool $create): string
    {
        if (!$this->isRemotePath($this->zipFilePath)) {
            return PathHelper::normalize($this->zipFilePath);
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'pathwise_zip_');
        if ($tempFile === false) {
            throw new CompressionException("Unable to allocate temporary ZIP path for {$this->zipFilePath}");
        }

        $this->cleanupWorkingZipPath = true;
        $this->syncWorkingZipOnClose = true;
        $normalizedTemp = PathHelper::normalize($tempFile);

        if (!$create && FlysystemHelper::fileExists($this->zipFilePath)) {
            try {
                $this->doCopyFlysystemFileToLocal($this->zipFilePath, $normalizedTemp);
            } catch (\Throwable $cause) {
                $this->doUnlinkFileSilently($normalizedTemp);

                throw new CompressionException("Unable to read ZIP archive: {$this->zipFilePath}", 0, $cause);
            }
        } elseif (!$create) {
            $this->doUnlinkFileSilently($normalizedTemp);

            throw new CompressionException("ZIP archive does not exist: {$this->zipFilePath}");
        } else {
            $this->doUnlinkFileSilently($normalizedTemp);
        }

        return $normalizedTemp;
    }

    private function doRunSilently(callable $operation): void
    {
        set_error_handler(static fn(): bool => true);

        try {
            $operation();
        } finally {
            restore_error_handler();
        }
    }

    private function doShouldIncludePath(string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', ltrim($relativePath, '/'));
        if ($relativePath === '') {
            return true;
        }

        if ($this->includePatterns !== []) {
            $matchesInclude = false;
            foreach ($this->includePatterns as $pattern) {
                if (fnmatch($pattern, $relativePath)) {
                    $matchesInclude = true;

                    break;
                }
            }
            if (!$matchesInclude) {
                return false;
            }
        }

        return !$this->doMatchesAnyPattern($this->excludePatterns, $relativePath)
            && !$this->doMatchesAnyPattern($this->ignorePatterns, $relativePath);
    }

    private function doShouldTraverseDirectory(string $relativePath): bool
    {
        $normalized = str_replace('\\', '/', trim($relativePath, '/'));
        if ($normalized === '') {
            return true;
        }

        foreach ([$this->excludePatterns, $this->ignorePatterns] as $patterns) {
            foreach ($patterns as $pattern) {
                $pattern = trim($pattern);
                if ($pattern === '') {
                    continue;
                }
                if (fnmatch(rtrim($pattern, '/'), $normalized) || fnmatch(rtrim($pattern, '/') . '/*', $normalized . '/x')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @throws \Throwable
     */
    private function doSyncWorkingZipIfNeeded(): void
    {
        StreamTransferHelper::syncLocalFileToPathOrThrow(
            $this->syncWorkingZipOnClose,
            $this->workingZipPath,
            $this->zipFilePath,
            fn(\Throwable $cause): CompressionException => new CompressionException("Unable to stream ZIP archive: {$this->workingZipPath}", 0, $cause),
        );
    }

    private function doUnlinkFileSilently(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $this->doRunSilently(static fn(): bool => unlink($path));
    }
}
