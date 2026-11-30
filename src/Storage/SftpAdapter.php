<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Storage;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use phpseclib4\Crypt\Common\PrivateKey;
use phpseclib4\Exception\FileSystemException;
use phpseclib4\Net\SFTP;

/**
 * Temporary first-party Flysystem adapter for native phpseclib 4.
 *
 * A server-enforced restricted account is required for tenant isolation.
 * See docs/storage-adapters.rst for the upstream replacement policy.
 */
final class SftpAdapter implements FilesystemAdapter
{
    private const int DIRECTORY = 2;

    private const int NO_SUCH_FILE = 2;

    private const int REGULAR_FILE = 1;

    private readonly PortableVisibilityConverter $permissions;

    private readonly string $root;

    private ?SFTP $connection = null;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly string $host,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string|PrivateKey $credential,
        private readonly string $hostFingerprint,
        string $root,
        private readonly int $port = 22,
        private readonly int $timeout = 10,
    ) {
        if (!class_exists(SFTP::class)) {
            throw new \InvalidArgumentException('SFTP requires phpseclib/phpseclib ^4.0.4.');
        }
        if ($host === '' || $username === '' || $port < 1 || $port > 65535 || $timeout < 1) {
            throw new \InvalidArgumentException('Invalid SFTP connection configuration.');
        }
        if (preg_match('~^SHA256:[A-Za-z0-9+/]{43}$~D', $hostFingerprint) !== 1) {
            throw new \InvalidArgumentException('A trusted OpenSSH SHA256 host fingerprint is required.');
        }
        if (!str_starts_with($root, '/')) {
            throw new \InvalidArgumentException('SFTP root must be absolute.');
        }
        $this->root = '/' . self::validatePath(trim($root, '/'));
        $this->permissions = new PortableVisibilityConverter();
    }

    #[\Override]
    public function copy(string $source, string $destination, Config $config): void
    {
        $stream = null;

        try {
            $stream = $this->readStream($source);
            if ($config->get(Config::OPTION_VISIBILITY) === null && $config->get(Config::OPTION_RETAIN_VISIBILITY, true)) {
                $config = $config->withSetting(Config::OPTION_VISIBILITY, $this->visibility($source)->visibility());
            }
            $this->writeStream($destination, $stream, $config);
        } catch (\Throwable $exception) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $exception);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    #[\Override]
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $visibility = $config->get(Config::OPTION_DIRECTORY_VISIBILITY, $config->get(Config::OPTION_VISIBILITY));
            $mode = is_string($visibility)
                ? $this->permissions->forDirectory($visibility)
                : $this->permissions->defaultForDirectories();
            $this->client()->mkdir($this->location($path), $mode, true);
        } catch (\Throwable $exception) {
            throw UnableToCreateDirectory::atLocation($path, 'SFTP directory creation failed.', $exception);
        }
    }

    #[\Override]
    public function delete(string $path): void
    {
        try {
            $this->client()->delete($this->location($path, false), false);
        } catch (FileSystemException $exception) {
            if ($exception->getCode() !== self::NO_SUCH_FILE) {
                throw UnableToDeleteFile::atLocation($path, 'SFTP delete failed.', $exception);
            }
        } catch (\Throwable $exception) {
            throw UnableToDeleteFile::atLocation($path, 'SFTP delete failed.', $exception);
        }
    }

    #[\Override]
    public function deleteDirectory(string $path): void
    {
        try {
            $location = $this->location($path, false);
            $stat = $this->statOrNull($path);
            if ($stat === null) {
                return;
            }
            if (($stat['type'] ?? null) !== self::DIRECTORY) {
                throw new \RuntimeException('SFTP path is not a directory.');
            }
            $this->client()->delete($location, true);
        } catch (\Throwable $exception) {
            throw UnableToDeleteDirectory::atLocation($path, 'SFTP directory deletion failed.', $exception);
        }
    }

    #[\Override]
    public function directoryExists(string $path): bool
    {
        try {
            return ($this->statOrNull($path)['type'] ?? null) === self::DIRECTORY;
        } catch (\Throwable $exception) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $exception);
        }
    }

    #[\Override]
    public function fileExists(string $path): bool
    {
        try {
            return ($this->statOrNull($path)['type'] ?? null) === self::REGULAR_FILE;
        } catch (\Throwable $exception) {
            throw UnableToCheckFileExistence::forLocation($path, $exception);
        }
    }

    #[\Override]
    public function fileSize(string $path): FileAttributes
    {
        return $this->metadata($path, FileAttributes::ATTRIBUTE_FILE_SIZE);
    }

    #[\Override]
    public function lastModified(string $path): FileAttributes
    {
        return $this->metadata($path, FileAttributes::ATTRIBUTE_LAST_MODIFIED);
    }

    /** @return iterable<StorageAttributes> */
    #[\Override]
    public function listContents(string $path, bool $deep): iterable
    {
        try {
            foreach ($this->client()->rawlist($this->location($path)) as $name => $stat) {
                $name = (string) $name;
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $entry = $this->listingEntry($path, $name, $stat);
                if ($entry === null) {
                    continue;
                }
                yield $entry;
                if ($deep && $entry->isDir()) {
                    yield from $this->listContents($entry->path(), true);
                }
            }
        } catch (\Throwable $exception) {
            throw UnableToListContents::atLocation($path, $deep, $exception);
        }
    }

    #[\Override]
    public function mimeType(string $path): FileAttributes
    {
        try {
            $sample = $this->client()->get($this->location($path), null, 0, 8192);
            $mime = new \finfo(FILEINFO_MIME_TYPE)->buffer($sample);
            if (!is_string($mime)) {
                throw new \RuntimeException('Unable to detect SFTP MIME type.');
            }

            return new FileAttributes($path, mimeType: $mime);
        } catch (\Throwable $exception) {
            throw UnableToRetrieveMetadata::mimeType($path, 'SFTP MIME detection failed.', $exception);
        }
    }

    #[\Override]
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $from = $this->location($source, false);
            $to = $this->location($destination, false);
            if ($from === $to) {
                return;
            }
            $this->ensureParent($destination, $config);
            $this->client()->rename($from, $to);
        } catch (\Throwable $exception) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $exception);
        }
    }

    #[\Override]
    public function read(string $path): string
    {
        try {
            $size = $this->fileSize($path)->fileSize();
            $contents = $this->client()->get($this->location($path));
            if (strlen($contents) !== $size) {
                throw new \RuntimeException('Incomplete SFTP read.');
            }

            return $contents;
        } catch (\Throwable $exception) {
            throw UnableToReadFile::fromLocation($path, 'SFTP read failed.', $exception);
        }
    }

    /** @return resource */
    #[\Override]
    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) {
            throw UnableToReadFile::fromLocation($path, 'Unable to allocate SFTP stream.');
        }

        try {
            $size = $this->fileSize($path)->fileSize();
            $this->client()->get($this->location($path), $stream);
            if (ftell($stream) !== $size || !rewind($stream)) {
                throw new \RuntimeException('Incomplete SFTP stream.');
            }

            return $stream;
        } catch (\Throwable $exception) {
            fclose($stream);

            throw UnableToReadFile::fromLocation($path, 'SFTP stream read failed.', $exception);
        }
    }

    #[\Override]
    public function setVisibility(string $path, string $visibility): void
    {
        try {
            $mode = $this->directoryExists($path)
                ? $this->permissions->forDirectory($visibility)
                : $this->permissions->forFile($visibility);
            $this->client()->chmod($this->location($path), $mode);
        } catch (\Throwable $exception) {
            throw UnableToSetVisibility::atLocation($path, 'SFTP visibility change failed.', $exception);
        }
    }

    #[\Override]
    public function visibility(string $path): FileAttributes
    {
        return $this->metadata($path, FileAttributes::ATTRIBUTE_VISIBILITY);
    }

    #[\Override]
    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents, $config);
    }

    /** @param resource $contents */
    #[\Override]
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->upload($path, $contents, $config);
    }

    /** @throws \InvalidArgumentException */
    private static function validatePath(string $path): string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Invalid SFTP relative path.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Invalid SFTP path segment.');
            }
        }

        return trim($path, '/');
    }

    /**
     * @param array<array-key, mixed> $stat
     * @throws \RuntimeException
     */
    private function attributes(string $path, array $stat): FileAttributes
    {
        $size = $stat['size'] ?? null;
        $mode = $stat['mode'] ?? null;
        $modified = $stat['mtime'] ?? null;
        if (!is_int($size) || $size < 0 || !is_int($mode) || !is_int($modified)) {
            throw new \RuntimeException('Incomplete SFTP file metadata.');
        }

        return new FileAttributes($path, $size, $this->permissions->inverseForFile($mode & 0777), $modified);
    }

    /** @throws \Throwable */
    private function client(): SFTP
    {
        if ($this->connection?->isConnected() && $this->connection->isAuthenticated()) {
            return $this->connection;
        }
        $client = new SFTP($this->host, $this->port, $this->timeout);

        try {
            $key = $client->getServerPublicHostKey();
            $encoded = is_string($key) ? explode(' ', $key, 2)[1] ?? '' : '';
            $raw = base64_decode($encoded, true);
            if ($raw === false || $raw === '' || !hash_equals(
                $this->hostFingerprint,
                'SHA256:' . rtrim(base64_encode(hash('sha256', $raw, true)), '='),
            )) {
                throw new \RuntimeException('SFTP host key verification failed.');
            }
            if (!$client->login($this->username, $this->credential)) {
                throw new \RuntimeException('SFTP authentication failed.');
            }
            $client->disableStatCache();
        } catch (\Throwable $exception) {
            $client->disconnect();

            throw $exception;
        }

        return $this->connection = $client;
    }

    /** @throws \League\Flysystem\FilesystemException */
    private function ensureParent(string $path, Config $config): void
    {
        $parent = dirname($path);
        if ($parent !== '.' && $parent !== '') {
            $this->createDirectory($parent, $config);
        }
    }

    /** @throws \RuntimeException|\InvalidArgumentException */
    private function listingEntry(string $path, string $name, mixed $stat): ?StorageAttributes
    {
        if ($name === '' || str_contains($name, '/') || !is_array($stat)) {
            throw new \RuntimeException('Invalid SFTP listing entry.');
        }
        $child = ltrim($path . '/' . self::validatePath($name), '/');

        return match ($stat['type'] ?? null) {
            self::DIRECTORY => new DirectoryAttributes($child),
            self::REGULAR_FILE => $this->attributes($child, $stat),
            default => null,
        };
    }

    /** @throws \InvalidArgumentException */
    private function location(string $path, bool $allowRoot = true): string
    {
        $path = self::validatePath($path);
        if ($path === '' && !$allowRoot) {
            throw new \InvalidArgumentException('SFTP root mutation is not allowed.');
        }

        return $path === '' ? $this->root : rtrim($this->root, '/') . '/' . $path;
    }

    /** @throws UnableToRetrieveMetadata */
    private function metadata(string $path, string $type): FileAttributes
    {
        try {
            $stat = $this->statOrNull($path);
            if ($stat === null || ($stat['type'] ?? null) !== self::REGULAR_FILE) {
                throw new \RuntimeException('SFTP path is not a regular file.');
            }

            return $this->attributes($path, $stat);
        } catch (\Throwable $exception) {
            throw UnableToRetrieveMetadata::create($path, $type, 'SFTP metadata retrieval failed.', $exception);
        }
    }

    /**
     * @param resource $stream
     * @throws \Throwable
     */
    private function putStream(SFTP $client, string $location, mixed $stream): int
    {
        $size = 0;
        $client->put($location, static function (int $length) use ($stream, &$size): ?string {
            $chunk = fread($stream, $length);
            if ($chunk === false || ($chunk === '' && !feof($stream))) {
                throw new \RuntimeException('Unable to read complete SFTP input stream.');
            }
            if ($chunk === '') {
                return null;
            }
            $size += strlen($chunk);

            return $chunk;
        }, SFTP::SOURCE_CALLBACK);

        return $size;
    }

    /**
     * @return array<array-key, mixed>|null
     * @throws \Throwable
     */
    private function statOrNull(string $path): ?array
    {
        try {
            return $this->client()->lstat($this->location($path));
        } catch (FileSystemException $exception) {
            if ($exception->getCode() !== self::NO_SUCH_FILE) {
                throw $exception;
            }

            return null;
        }
    }

    /**
     * @param string|resource $contents
     * @throws UnableToWriteFile
     */
    private function upload(string $path, #[\SensitiveParameter] mixed $contents, Config $config): void
    {
        try {
            $location = $this->location($path, false);
            $visibility = $config->get(Config::OPTION_VISIBILITY, 'private');
            if (!is_string($visibility)) {
                throw new \InvalidArgumentException('Invalid SFTP file visibility.');
            }
            $mode = $this->permissions->forFile($visibility);
            $this->ensureParent($path, $config);
            $client = $this->client();
            $size = is_string($contents)
                ? strlen($contents)
                : $this->putStream($client, $location, $contents);
            if (is_string($contents)) {
                $client->put($location, $contents);
            }
            if ($this->fileSize($path)->fileSize() !== $size) {
                throw new \RuntimeException('Incomplete SFTP write.');
            }
            $client->chmod($location, $mode);
        } catch (\Throwable $exception) {
            // A failed streaming write can leave outstanding protocol packets.
            $connection = $this->connection;
            $this->connection = null;
            try {
                $connection?->disconnect();
            } catch (\Throwable) {
                // Keep the original failure as the operation's cause.
            }

            throw UnableToWriteFile::atLocation($path, 'SFTP write failed.', $exception);
        }
    }
}
