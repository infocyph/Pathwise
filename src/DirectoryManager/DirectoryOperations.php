<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\DirectoryManager;

use FilesystemIterator;
use Infocyph\Pathwise\Core\ExecutionStrategy;
use Infocyph\Pathwise\Core\SyncComparison;
use Infocyph\Pathwise\DirectoryManager\Concerns\DirectoryOperationsEntryConcern;
use Infocyph\Pathwise\DirectoryManager\Concerns\DirectoryOperationsSyncConcern;
use Infocyph\Pathwise\DirectoryManager\Concerns\DirectoryOperationsZipConcern;
use Infocyph\Pathwise\Exceptions\DirectoryOperationException;
use Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException;
use Infocyph\Pathwise\Integration\Runwire\RunwireScopedConcern;
use Infocyph\Pathwise\Results\SyncReport;
use Infocyph\Pathwise\Security\ZipEntryValidator;
use Infocyph\Pathwise\Utils\FlysystemHelper;
use Infocyph\Pathwise\Utils\PathHelper;
use Infocyph\Pathwise\Utils\PermissionsHelper;
use InvalidArgumentException;
use League\Flysystem\DirectoryListing;
use League\Flysystem\StorageAttributes;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type StorageEntry array<string, mixed>
 * @phpstan-type DetailedContentItem array{
 *     path: string,
 *     type: string,
 *     size: int,
 *     permissions: string|null,
 *     last_modified: int
 * }
 * @phpstan-type FindCriteria array{
 *     name?: string,
 *     extension?: string,
 *     permissions?: int,
 *     minSize?: int,
 *     maxSize?: int
 * }
 * @api
 */
class DirectoryOperations
{
    use DirectoryOperationsEntryConcern;
    use DirectoryOperationsSyncConcern;
    use DirectoryOperationsZipConcern;
    use RunwireScopedConcern;

    private ExecutionStrategy $executionStrategy = ExecutionStrategy::AUTO;

    private float $maxCompressionRatio = ZipEntryValidator::DEFAULT_MAX_COMPRESSION_RATIO;

    private int $maxEntries = ZipEntryValidator::DEFAULT_MAX_ENTRIES;

    private int $maxEntryUncompressedBytes = ZipEntryValidator::DEFAULT_MAX_ENTRY_UNCOMPRESSED_BYTES;

    private int $maxTotalUncompressedBytes = ZipEntryValidator::DEFAULT_MAX_TOTAL_UNCOMPRESSED_BYTES;

    private ?string $zipDestination = null;

    /**
     * Constructor to initialize the directory path.
     *
     * @param string $path The path to the directory.
     *
     * @throws InvalidArgumentException If the path is not a valid directory.
     */
    public function __construct(protected string $path)
    {
        $this->path = PathHelper::normalize($path);
    }

    /**
     * Copies the contents of the directory to the specified destination.
     *
     * @param string $destination The path to the destination directory.
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     */
    public function copy(string $destination, ?callable $progress = null): self
    {
        if (!FlysystemHelper::directoryExists($this->path)) {
            throw new DirectoryOperationException("Source directory does not exist: {$this->path}");
        }

        $destination = PathHelper::normalize($destination);
        $this->assertDestinationOutsideSource($destination, 'copy');
        if (!FlysystemHelper::directoryExists($destination)) {
            FlysystemHelper::createDirectory($destination);
        }

        if ($this->attemptNativeCopy($destination, $progress)) {
            return $this;
        }

        $this->emitCopyProgress($progress, 0);

        FlysystemHelper::copyDirectory($this->path, $destination);

        $this->emitCopyProgress($progress, 1);

        return $this;
    }

    /**
     * Creates the directory.
     *
     * @param int $permissions The permissions to set for the newly created directory.
     * @param bool $recursive Whether to create the directory recursively.
     *
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function create(int $permissions = 0755, bool $recursive = true): self
    {
        if (FlysystemHelper::directoryExists($this->path)) {
            return $this;
        }

        if (!$recursive && !$this->parentDirectoryExists($this->path)) {
            throw new DirectoryOperationException("Parent directory does not exist: {$this->path}");
        }

        FlysystemHelper::createDirectory($this->path);
        if ($this->isLocalPath($this->path) && is_dir($this->path)) {
            $this->applyPermissionsSilently($this->path, $permissions);
        }

        return $this;
    }

    /**
     * Creates a temporary directory with a unique name in the system's temporary directory.
     *
     * @return string The path to the temporary directory.
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     */
    public function createTempDir(): string
    {
        $tempDir = PathHelper::createTempDirectory('pathwise_');
        if (!is_string($tempDir)) {
            throw new DirectoryOperationException('Unable to create temporary directory.');
        }

        return $tempDir;
    }

    /**
     * Deletes the directory.
     *
     * @param bool $recursive Whether to delete the contents of the directory first.
     *
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function delete(bool $recursive = false): self
    {
        if (!FlysystemHelper::directoryExists($this->path)) {
            return $this;
        }

        if ($recursive) {
            FlysystemHelper::deleteDirectory($this->path);

            return $this;
        }

        foreach (FlysystemHelper::listContentsListing($this->path, false) as $_item) {
            throw new DirectoryOperationException("Directory is not empty: {$this->path}");
        }

        FlysystemHelper::deleteDirectory($this->path);

        return $this;
    }

    /**
     * Finds files in the current directory based on the given criteria.
     *
     * Criteria that can be specified are:
     * - name: string to search for in the filename
     * - extension: string to match the file extension to
     * - permissions: integer to match the file permissions to
     * - minSize: minimum size of the file
     * - maxSize: maximum size of the file
     *
     * @param array<string, mixed> $criteria The criteria to match against.
     *
     * @return list<string> A list of file paths that match the criteria.
     *
     * @throws UnsupportedStorageOperationException|InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function find(array $criteria = []): array
    {
        $results = [];
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $criteria = $this->validateFindCriteria($criteria, $isWindows);

        foreach ($this->iterateResolvedEntries(true, true) as $entry) {
            $resolvedPath = $entry['path'];
            $item = $entry['item'];
            $size = $this->entrySize($item);

            if (!$this->matchesFindCriteria($criteria, $resolvedPath, $size)) {
                continue;
            }

            $results[] = $resolvedPath;
        }

        return $results;
    }

    /**
     * Flatten the directory structure and return an array of file paths.
     *
     * @param callable|null $filter Optional callback with signature:
     *                              fn(string $path, array $metadata): bool
     *
     * @return list<string> An array of file paths.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function flatten(?callable $filter = null): array
    {
        $flattened = [];
        foreach ($this->iterateResolvedEntries(true, true) as $entry) {
            $resolvedPath = $entry['path'];
            $item = $entry['item'];
            if (!$this->invokeFilter($filter, $resolvedPath, $item)) {
                continue;
            }

            $flattened[] = $resolvedPath;
        }

        return $flattened;
    }

    /**
     * Get the maximum depth of the directory.
     *
     * @return int The maximum depth of the directory.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function getDepth(): int
    {
        $maxDepth = 0;
        foreach ($this->iterateResolvedEntries(true, false) as $entry) {
            $relative = $entry['relative'];
            $depth = substr_count(trim(str_replace('\\', '/', $relative), '/'), '/');
            $maxDepth = max($maxDepth, $depth);
        }

        return $maxDepth;
    }

    /**
     * Gets an iterator that traverses the local directory tree.
     *
     * @return RecursiveIteratorIterator<RecursiveDirectoryIterator> An iterator that traverses the directory tree.
     * @throws \Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException
     */
    public function getIterator(): RecursiveIteratorIterator
    {
        if (!$this->isLocalPath($this->path) || !is_dir($this->path)) {
            throw new UnsupportedStorageOperationException(
                "Native iteration is only available for local directories: {$this->path}",
            );
        }

        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
        );
    }

    /**
     * Gets the current permissions of the directory.
     *
     * @return int The current permissions of the directory.
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException
     */
    public function getPermissions(): int
    {
        if (!$this->isLocalPath($this->path) || !file_exists($this->path)) {
            throw new UnsupportedStorageOperationException(
                "POSIX permissions are only available for local directories: {$this->path}",
            );
        }

        $permissions = fileperms($this->path);
        if ($permissions === false) {
            throw new DirectoryOperationException("Unable to retrieve permissions for directory: {$this->path}");
        }

        return $permissions & 0777;
    }

    /**
     * Returns an array of items in the directory.
     *
     * @param bool $detailed Whether to return detailed information about each item.
     * @param callable|null $filter Optional callback with signature:
     *                              fn(string $path, array $metadata): bool
     *
     * @return array<int, string|DetailedContentItem> An array of items in the directory.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function listContents(bool $detailed = false, ?callable $filter = null): array
    {
        $contents = [];
        foreach ($this->iterateResolvedEntries(true, false) as $entry) {
            $resolvedPath = $entry['path'];
            $item = $entry['item'];
            if (!$this->invokeFilter($filter, $resolvedPath, $item)) {
                continue;
            }

            if (!$detailed) {
                $contents[] = $resolvedPath;

                continue;
            }

            $contents[] = $this->buildDetailedContentItem($resolvedPath, $item);
        }

        return $contents;
    }

    /**
     * List directory contents as a DirectoryListing object.
     *
     * @param bool $deep Whether to list contents recursively. Defaults to true.
     *
     * @return DirectoryListing<StorageAttributes> The directory listing.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function listContentsListing(bool $deep = true): DirectoryListing
    {
        return FlysystemHelper::listContentsListing($this->path, $deep);
    }

    /**
     * Lists the current permissions of the directory in a string like 'rwxr-x--'.
     *
     * @return string The current permissions of the directory.
     *
     * @throws DirectoryOperationException|UnsupportedStorageOperationException
     */
    public function listPermissions(): string
    {
        return PermissionsHelper::formatPermissions($this->getPermissions());
    }

    /**
     * Returns a sorted array of the directory's first-level contents.
     *
     * @param string $sortOrder The sort order of the contents. Defaults to 'asc'.
     *
     * @return list<string> An array of the directory's contents, sorted by the given order.
     *
     * @throws \InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function listSortedContents(string $sortOrder = 'asc'): array
    {
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Invalid sort order: {$sortOrder}.");
        }

        $contents = [];

        foreach ($this->iterateResolvedEntries(false, false) as $entry) {
            $relative = $entry['relative'];
            $contents[] = basename(str_replace('\\', '/', $relative));
        }

        sort($contents, SORT_STRING);
        if ($sortOrder !== 'asc') {
            $contents = array_reverse($contents);
        }

        return $contents;
    }

    /**
     * Moves the directory to the given destination.
     *
     * @param string $destination The path to move the directory to.
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \InvalidArgumentException
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     */
    public function move(string $destination): self
    {
        if (!FlysystemHelper::directoryExists($this->path)) {
            throw new DirectoryOperationException("Directory does not exist: {$this->path}");
        }

        $destination = PathHelper::normalize($destination);
        $this->assertDestinationOutsideSource($destination, 'move');
        FlysystemHelper::moveDirectory($this->path, $destination);

        $this->path = $destination;

        return $this;
    }

    /**
     * Set the execution strategy for directory operations.
     *
     * @param ExecutionStrategy $executionStrategy The execution strategy to use.
     * @return self This instance for method chaining.
     */
    public function setExecutionStrategy(ExecutionStrategy $executionStrategy): self
    {
        $this->executionStrategy = $executionStrategy;

        return $this;
    }

    /**
     * Configure unzip resource limits. A value of zero disables that limit.
     *
     * @throws InvalidArgumentException
     */
    public function setExtractionLimits(
        int $maxEntries = ZipEntryValidator::DEFAULT_MAX_ENTRIES,
        int $maxEntryUncompressedBytes = ZipEntryValidator::DEFAULT_MAX_ENTRY_UNCOMPRESSED_BYTES,
        int $maxTotalUncompressedBytes = ZipEntryValidator::DEFAULT_MAX_TOTAL_UNCOMPRESSED_BYTES,
        float $maxCompressionRatio = ZipEntryValidator::DEFAULT_MAX_COMPRESSION_RATIO,
    ): self {
        ZipEntryValidator::validateArchiveLimits(
            $maxEntries,
            $maxEntryUncompressedBytes,
            $maxTotalUncompressedBytes,
            $maxCompressionRatio,
        );
        $this->maxEntries = $maxEntries;
        $this->maxEntryUncompressedBytes = $maxEntryUncompressedBytes;
        $this->maxTotalUncompressedBytes = $maxTotalUncompressedBytes;
        $this->maxCompressionRatio = $maxCompressionRatio;

        return $this;
    }

    /**
     * Set the permissions of the directory to the given value.
     *
     * @param int $permissions The new permissions for the directory.
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException
     */
    public function setPermissions(int $permissions): self
    {
        if (!$this->isLocalPath($this->path) || !file_exists($this->path)) {
            throw new UnsupportedStorageOperationException(
                "POSIX permissions are only available for local directories: {$this->path}",
            );
        }

        if (!chmod($this->path, $permissions)) {
            throw new DirectoryOperationException("Unable to set permissions for directory: {$this->path}");
        }

        return $this;
    }

    /**
     * Set the visibility of the directory.
     *
     * @param string $visibility The visibility to set (e.g., 'public' or 'private').
     *
     * @return self This instance for method chaining.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function setVisibility(string $visibility): self
    {
        FlysystemHelper::setVisibility($this->path, $visibility);

        return $this;
    }

    /**
     * Calculates the total size of all files in the directory.
     *
     * @param callable|null $filter Optional callback with signature:
     *                              fn(string $path, array $metadata): bool
     *
     * @return int The total size of all files that pass the filter in bytes.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    public function size(?callable $filter = null): int
    {
        $size = 0;
        foreach ($this->iterateResolvedEntries(true, true) as $entry) {
            $resolvedPath = $entry['path'];
            $item = $entry['item'];
            if (!$this->invokeFilter($filter, $resolvedPath, $item)) {
                continue;
            }

            $size += $this->entrySize($item);
        }

        return $size;
    }

    /**
     * Mirror the source directory to destination and return a diff report.
     *
     * @throws DirectoryOperationException|\League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function syncTo(
        string $destination,
        bool $deleteOrphans = true,
        ?callable $progress = null,
        ?SyncComparison $comparison = null,
    ): SyncReport {
        $this->assertSourceDirectoryExists();
        $destination = PathHelper::normalize($destination);
        $this->assertDestinationOutsideSource($destination, 'synchronize');
        $destination = $this->ensureDirectoryExists($destination);
        $report = $this->newSyncReport();
        $sourceEntries = [];

        $sourceLocation = $this->storageLocation($this->path);
        $sourceItems = $this->listStorageEntries($this->path, true);
        $comparison ??= SyncComparison::CHECKSUM;
        $current = 0;

        foreach ($sourceItems as $item) {
            $relative = $this->relativeStoragePath($sourceLocation, $this->entryPath($item));
            if ($relative === '') {
                continue;
            }

            $current++;
            $this->syncOneItem($destination, $relative, $item, $sourceEntries, $report, $comparison);
            $this->emitSyncProgress($progress, $relative, $current, null);
        }

        if ($deleteOrphans) {
            $this->deleteSyncOrphans($destination, $sourceEntries, $report);
        }

        return $this->finalizeSyncReport($report);
    }

    /**
     * Extracts the contents of a zip file to the directory represented by this object.
     *
     * @param string $source The path to the zip file.
     *
     * @throws DirectoryOperationException|\League\Flysystem\FilesystemException|\Infocyph\Pathwise\Exceptions\NativeExecutionException
     * @throws \Infocyph\Pathwise\Exceptions\UnsafeArchiveEntryException|\Throwable|\Infocyph\Pathwise\Exceptions\CompressionException|\LogicException
     */
    public function unzip(string $source): self
    {
        $this->checkpointRunwire();
        $source = PathHelper::normalize($source);
        $this->assertZipSourceExists($source);
        [$localSource, $cleanupSource] = $this->prepareLocalZipSource($source);

        try {
            $validatedEntries = $this->validateZipEntries($localSource, $source);
            $this->ensureDirectoryExists($this->path);

            if ($this->tryNativeUnzip($localSource, $source)) {
                return $this;
            }

            $this->extractZipContents($localSource, $source, $validatedEntries);

            return $this;
        } finally {
            $this->cleanupTemporaryFile($cleanupSource, $localSource);
        }
    }

    /**
     * Get the visibility of the directory.
     *
     * @return string|null The visibility, or null if not available.
     *
     * @throws DirectoryOperationException If the directory does not exist.
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    public function visibility(): ?string
    {
        if (!FlysystemHelper::directoryExists($this->path)) {
            throw new DirectoryOperationException("Directory does not exist: {$this->path}");
        }

        return FlysystemHelper::visibility($this->path);
    }

    /**
     * Zip the contents of the directory to a file.
     *
     * @param string $destination The path to the zip file.
     * @throws \Throwable
     */
    public function zip(string $destination): self
    {
        $this->checkpointRunwire();
        $this->assertSourceDirectoryExists();
        $destination = PathHelper::normalize($destination);
        $useLocalDestination = $this->isLocalPath($destination);

        if ($this->tryNativeZip($destination, $useLocalDestination)) {
            return $this;
        }

        $this->zipDestination = $destination;
        $zipPath = $this->prepareZipPath($destination, $useLocalDestination);
        $zip = $this->openZipArchive($zipPath, $destination, $useLocalDestination);
        $stagingDirectory = null;

        try {
            $stagingDirectory = $this->addContentsToZip($zip, $zipPath);
            if (!$zip->close()) {
                throw new DirectoryOperationException("Unable to save ZIP archive at '{$destination}'.");
            }
        } catch (\Throwable $exception) {
            $zip->close();

            throw $exception;
        } finally {
            if (is_string($stagingDirectory)) {
                PathHelper::deleteDirectory($stagingDirectory);
            }
            $this->zipDestination = null;
        }

        if (!$useLocalDestination) {
            $this->persistZipToDestination($zipPath, $destination);
        }

        return $this;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\DirectoryOperationException
     * @throws \RuntimeException
     * @throws InvalidArgumentException
     */
    private function assertDestinationOutsideSource(string $destination, string $operation): void
    {
        if (FlysystemHelper::isSameOrDescendant($this->path, $destination)) {
            throw new DirectoryOperationException(
                "Cannot {$operation} directory '{$this->path}' into itself or one of its descendants.",
            );
        }
    }

    /**
     * @return \Generator<int, array{path: string, relative: string, item: StorageEntry}>
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \LogicException|\Throwable
     */
    private function iterateResolvedEntries(bool $deep, bool $filesOnly): \Generator
    {
        $sourceLocation = $this->storageLocation($this->path);

        foreach ($this->listStorageEntries($this->path, $deep) as $item) {
            $this->checkpointRunwire();
            if ($filesOnly && $this->entryType($item) !== 'file') {
                continue;
            }

            $relative = $this->relativeStoragePath($sourceLocation, $this->entryPath($item));
            if ($relative === '') {
                continue;
            }

            yield [
                'path' => $this->buildPath($this->path, $relative),
                'relative' => $relative,
                'item' => $item,
            ];
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @throws \InvalidArgumentException
     */
    private function optionalIntegerFindCriterion(array $criteria, string $name): ?int
    {
        if (!array_key_exists($name, $criteria)) {
            return null;
        }
        $value = $criteria[$name];
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Find criterion '{$name}' must be a non-negative integer.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $criteria
     * @throws \InvalidArgumentException
     */
    private function optionalStringFindCriterion(array $criteria, string $name): ?string
    {
        if (!array_key_exists($name, $criteria)) {
            return null;
        }
        $value = $criteria[$name];
        if (!is_string($value)) {
            throw new InvalidArgumentException("Find criterion '{$name}' must be a string.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $criteria
     * @return FindCriteria
     * @throws \Infocyph\Pathwise\Exceptions\UnsupportedStorageOperationException
     * @throws \InvalidArgumentException
     */
    private function validateFindCriteria(array $criteria, bool $isWindows): array
    {
        foreach (array_keys($criteria) as $name) {
            if (!in_array($name, ['name', 'extension', 'permissions', 'minSize', 'maxSize'], true)) {
                throw new InvalidArgumentException("Unknown find criterion: {$name}.");
            }
        }
        if ($isWindows && array_key_exists('permissions', $criteria)) {
            throw new UnsupportedStorageOperationException('Permission criteria are unsupported on Windows.');
        }

        $validated = [];
        $name = $this->optionalStringFindCriterion($criteria, 'name');
        $extension = $this->optionalStringFindCriterion($criteria, 'extension');
        $permissions = $this->optionalIntegerFindCriterion($criteria, 'permissions');
        $minSize = $this->optionalIntegerFindCriterion($criteria, 'minSize');
        $maxSize = $this->optionalIntegerFindCriterion($criteria, 'maxSize');
        if ($name !== null) {
            $validated['name'] = $name;
        }
        if ($extension !== null) {
            $validated['extension'] = $extension;
        }
        if ($permissions !== null) {
            $validated['permissions'] = $permissions;
        }
        if ($minSize !== null) {
            $validated['minSize'] = $minSize;
        }
        if ($maxSize !== null) {
            $validated['maxSize'] = $maxSize;
        }

        return $validated;
    }
}
