<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Utils;

/** @api */
class PathHelper
{
    /**
     * Changes the extension of a file path.
     *
     * @param string $path The file path to change the extension of.
     * @param string $newExtension The new extension to use.
     * @return string The modified file path with the new extension.
     *
     * @example
     * PathHelper::changeExtension('path/to/file.txt', 'docx');
     * // returns 'path/to/file.docx'
     */
    public static function changeExtension(string $path, string $newExtension): string
    {
        return self::normalize(
            pathinfo($path, PATHINFO_DIRNAME) . DIRECTORY_SEPARATOR . pathinfo($path, PATHINFO_FILENAME) . '.' . ltrim(
                $newExtension,
                '.',
            ),
        );
    }

    /**
     * Creates a directory with the given path and permissions.
     *
     * If the directory already exists, this function simply returns true.
     * If the directory does not exist, this function attempts to create it,
     * and returns true if successful, or false if not.
     *
     * @param string $path The path to the directory to create.
     * @param int $permissions The permissions to set for the directory.
     *
     * @return bool True if the directory was successfully created, false otherwise.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function createDirectory(string $path, int $permissions = 0755): bool
    {
        $isLocalDirectory = !self::hasScheme($path) && is_dir($path);
        if (FlysystemHelper::directoryExists($path) || $isLocalDirectory) {
            return true;
        }

        FlysystemHelper::createDirectory($path);
        if (!self::hasScheme($path)) {
            set_error_handler(static fn(): bool => true);

            try {
                chmod($path, $permissions);
            } finally {
                restore_error_handler();
            }
        }

        return true;
    }

    /**
     * Creates a temporary directory with a unique name in the system's temporary directory.
     *
     * @param string $prefix The prefix for the temporary directory's name.
     * @return string|false The path to the created temporary directory, or false on failure.
     */
    public static function createTempDirectory(string $prefix = 'temp_'): string|false
    {
        $safePrefix = preg_replace('/[^A-Za-z0-9_.-]/', '_', $prefix) ?? 'temp_';
        $safePrefix = substr($safePrefix !== '' ? $safePrefix : 'temp_', 0, 32);

        set_error_handler(static fn(): bool => true);

        try {
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $safePrefix . bin2hex(random_bytes(16));
                if (mkdir($tempDir, 0700)) {
                    return self::normalize($tempDir);
                }
            }
        } finally {
            restore_error_handler();
        }

        return false;
    }

    /**
     * Creates a temporary file with a unique name in the system's temporary directory.
     *
     * @param string $prefix The prefix for the temporary file's name.
     * @return string|false The path to the created temporary file, or false on failure.
     */
    public static function createTempFile(string $prefix = 'temp_'): string|false
    {
        $safePrefix = preg_replace('/[^A-Za-z0-9_.-]/', '_', $prefix) ?? 'temp_';

        return tempnam(sys_get_temp_dir(), substr($safePrefix !== '' ? $safePrefix : 'temp_', 0, 32));
    }

    /**
     * Recursively deletes a directory and all its contents.
     *
     * @param string $directory The path to the directory to delete.
     * @return bool True if the directory was successfully deleted, false otherwise.
     */
    public static function deleteDirectory(string $directory): bool
    {
        return self::deletePath($directory, true);
    }

    /**
     * Deletes a file.
     *
     * @param string $file The path to the file to delete.
     * @return bool True if the file was successfully deleted, false otherwise.
     */
    public static function deleteFile(string $file): bool
    {
        return self::deletePath($file, false);
    }

    /**
     * Returns the file extension of the given path.
     *
     * @param string $path The path to get the extension of.
     * @return string The file extension of the given path.
     */
    public static function getExtension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }

    /**
     * Returns the filename of the given path, optionally without extension.
     *
     * @param string $path The path to get the filename of.
     * @param bool $withExtension Whether to include the file extension in the result.
     * @return string The filename of the given path, optionally without extension.
     */
    public static function getFilename(string $path, bool $withExtension = true): string
    {
        return $withExtension ? basename($path) : pathinfo($path, PATHINFO_FILENAME);
    }

    /**
     * Determines the type of the specified path.
     *
     * This function checks if the provided path is a file, directory, or symbolic link.
     *
     * @param string $path The path to check.
     *
     * @return string|null Returns 'file' if the path is a file, 'directory' if it's a directory,
     *                     'link' if it's a symbolic link, or null if none of these.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function getPathType(string $path): ?string
    {
        if (FlysystemHelper::fileExists($path)) {
            return 'file';
        }

        if (FlysystemHelper::directoryExists($path)) {
            return 'directory';
        }

        return is_link($path) ? 'link' : null;
    }

    /**
     * Check if a path has a scheme (e.g., 's3://', 'ftp://').
     *
     * @param string $path The path to check.
     * @return bool True if the path has a scheme, false otherwise.
     */
    public static function hasScheme(string $path): bool
    {
        return preg_match('/^[a-zA-Z0-9._-]+:\/\//', $path) === 1;
    }

    /**
     * Checks if a given path is an absolute path.
     *
     * This method determines if the path is absolute by checking if it starts
     * with the directory separator on Unix-based systems or matches a drive letter
     * on Windows-based systems.
     *
     * @param string $path The path to check.
     * @return bool True if the path is absolute, false otherwise.
     */
    public static function isAbsolute(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (self::hasScheme($path)) {
            return true;
        }

        if (DIRECTORY_SEPARATOR === '/') {
            return str_starts_with($path, '/');
        }

        return preg_match('/^(?:[a-zA-Z]:[\\\\\\/]|\\\\\\\\)/', $path) === 1;
    }

    /**
     * Determines if the given path is valid.
     *
     * The given path is considered invalid if it contains any of the following characters:
     * - Less than (`<`)
     * - Greater than (`>`)
     * - Double quote (`"`)
     * - Pipe (`|`)
     * - Question mark (`?`)
     * - Asterisk (`*`)
     *
     * @param string $path The path to check.
     * @return bool True if the path is valid, false otherwise.
     */
    public static function isValidPath(string $path): bool
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }
        if (str_contains($path, '://') && preg_match('/^[A-Za-z][A-Za-z0-9._-]*:\/\/.+$/', $path) !== 1) {
            return false;
        }
        if (preg_match('/[<>"|?*]/', $path) === 1) {
            return false;
        }
        if (preg_match('/^[A-Za-z]:/', $path) === 1 && preg_match('~^[A-Za-z]:[\\\\/]~', $path) !== 1) {
            return false;
        }

        return true;
    }

    /**
     * Joins multiple path segments into a single path.
     *
     * This method takes an arbitrary number of path segments and returns a
     * single path that represents the concatenation of all of the segments.
     * Any redundant separators are collapsed, and any '.' or '..' segments
     * are eliminated.
     *
     * @param string ...$segments The segments to join.
     * @return string The joined path.
     * @psalm-taint-specialize
     */
    public static function join(string ...$segments): string
    {
        if ($segments === []) {
            return '';
        }

        $path = array_shift($segments);
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            if (self::hasScheme($path)) {
                $path = self::joinSchemeSegment($path, $segment);

                continue;
            }

            $path = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . ltrim($segment, '/\\');
        }

        return self::normalize($path);
    }

    /**
     * Normalize a path, collapsing any redundant separators and eliminating
     * any '.' or '..' segments.
     *
     * @param string $path The path to normalize.
     * @return string The normalized path.
     * @psalm-taint-specialize
     */
    public static function normalize(string $path): string
    {
        return self::normalizeUncached($path);
    }

    /**
     * Determines if the specified path exists.
     *
     * @param string $path The path to check.
     *
     * @return bool True if the path exists, false otherwise.
     *
     * @throws \League\Flysystem\FilesystemException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public static function pathExists(string $path): bool
    {
        if (file_exists($path)) {
            return true;
        }

        return FlysystemHelper::has($path);
    }

    /**
     * Get the relative path from the given from path to the given to path.
     *
     * @param string $from The path to get the relative path from.
     * @param string $to The path to get the relative path to.
     *
     * @return string The relative path from the given from path to the given to path.
     *
     * @example
     * PathHelper::relativePath('/var/www/html', '/var/www/html/js/app.js');
     * // returns 'js/app.js'
     * @example
     * PathHelper::relativePath('/var/www/html', '/var/www/assets/css/style.css');
     * // returns '../assets/css/style.css'
     *
     * @throws \InvalidArgumentException
     */
    public static function relativePath(string $from, string $to): string
    {
        self::assertCompatibleRelativePathRoots($from, $to);
        $from = array_values(array_filter(
            explode('/', str_replace('\\', '/', self::normalize($from))),
            static fn(string $segment): bool => $segment !== '',
        ));
        $to = array_values(array_filter(
            explode('/', str_replace('\\', '/', self::normalize($to))),
            static fn(string $segment): bool => $segment !== '',
        ));

        while (count($from) && count($to) && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return str_repeat('..' . DIRECTORY_SEPARATOR, count($from)) . implode(DIRECTORY_SEPARATOR, $to);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function sanitizeFilename(string $filename): string
    {
        return self::sanitizeSegment($filename);
    }

    /**
     * Sanitize one filename or path segment without rewriting a full path.
     *
     * @throws \InvalidArgumentException
     */
    public static function sanitizeSegment(string $segment): string
    {
        if (str_contains($segment, '/') || str_contains($segment, '\\')) {
            throw new \InvalidArgumentException('A path segment cannot contain directory separators.');
        }

        $sanitized = preg_replace('/[\x00-\x1F\x7F<>:"|?*]/', '', trim($segment)) ?? '';

        return trim($sanitized, " .\t\n\r\0\x0B");
    }

    /**
     * Converts a relative path to an absolute path.
     *
     * If the given path is already absolute, it is returned unchanged.
     * Otherwise, the given path is resolved relative to the specified base path.
     *
     * @param string $path The path to convert.
     * @param string|null $base The base path to resolve against if the given path is relative.
     * @return string The absolute path.
     */
    public static function toAbsolutePath(string $path, ?string $base = null): string
    {
        if (self::isAbsolute($path)) {
            return self::normalize($path);
        }
        $base ??= getcwd() ?: '.';

        return self::normalize(self::join($base, $path));
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function assertCompatibleRelativePathRoots(string $from, string $to): void
    {
        if (self::isAbsolute($from) !== self::isAbsolute($to)) {
            throw new \InvalidArgumentException('Cannot calculate a relative path between absolute and relative paths.');
        }

        $fromScheme = preg_match('/^([A-Za-z][A-Za-z0-9._-]*):\/\//', $from, $fromMatch) === 1
            ? strtolower($fromMatch[1])
            : null;
        $toScheme = preg_match('/^([A-Za-z][A-Za-z0-9._-]*):\/\//', $to, $toMatch) === 1
            ? strtolower($toMatch[1])
            : null;
        if ($fromScheme !== $toScheme) {
            throw new \InvalidArgumentException('Cannot calculate a relative path across different filesystems.');
        }

        $fromDrive = preg_match('~^([A-Za-z]):[\\\\/]~', $from, $fromDriveMatch) === 1
            ? strtolower($fromDriveMatch[1])
            : null;
        $toDrive = preg_match('~^([A-Za-z]):[\\\\/]~', $to, $toDriveMatch) === 1
            ? strtolower($toDriveMatch[1])
            : null;
        if ($fromDrive !== $toDrive) {
            throw new \InvalidArgumentException('Cannot calculate a relative path across different drive roots.');
        }
    }

    /**
     * @param list<string> $stack
     * @psalm-taint-specialize
     */
    private static function buildNormalizedPath(string $prefix, array $stack): string
    {
        $normalized = $prefix . implode(DIRECTORY_SEPARATOR, $stack);
        if ($normalized === '' && $prefix !== '') {
            return $prefix;
        }

        return $normalized;
    }

    private static function deletePath(string $path, bool $directory): bool
    {
        $isLocalPath = !self::hasScheme($path) && ($directory ? is_dir($path) : is_file($path));
        $exists = $directory
            ? FlysystemHelper::directoryExists(...)
            : FlysystemHelper::fileExists(...);
        $delete = $directory
            ? FlysystemHelper::deleteDirectory(...)
            : FlysystemHelper::delete(...);

        if (!$isLocalPath && !$exists($path)) {
            return false;
        }

        $delete($path);

        return !$exists($path);
    }

    /**
     * @return array{string, string}
     * @psalm-taint-specialize
     */
    private static function extractPathPrefix(string $path): array
    {
        if (preg_match('/^[a-zA-Z]:[\\\\\\/]/', $path) === 1) {
            return [strtoupper(substr($path, 0, 2)) . DIRECTORY_SEPARATOR, substr($path, 3)];
        }

        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return [DIRECTORY_SEPARATOR, ltrim($path, DIRECTORY_SEPARATOR)];
        }

        return ['', $path];
    }

    /** @psalm-taint-specialize */
    private static function joinSchemeSegment(string $path, string $segment): string
    {
        if (preg_match('/^([a-zA-Z0-9._-]+):\/\/(.*)$/', $path, $matches) !== 1) {
            return rtrim(str_replace('\\', '/', $path), '/') . '/' . ltrim(str_replace('\\', '/', $segment), '/');
        }

        $scheme = strtolower($matches[1]);
        $base = trim(str_replace('\\', '/', $matches[2]), '/');
        $next = trim(str_replace('\\', '/', $segment), '/');
        if ($next === '') {
            return $scheme . '://' . $base;
        }

        $base = $base === '' ? $next : $base . '/' . $next;

        return $scheme . '://' . $base;
    }

    /**
     * @return list<string>
     * @psalm-taint-specialize
     */
    private static function normalizePathParts(string $path, bool $hasAbsolutePrefix): array
    {
        $parts = preg_split('/[\\\\\\/]+/', $path, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return [];
        }

        $stack = [];

        foreach ($parts as $part) {
            if ($part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($stack !== [] && end($stack) !== '..') {
                    array_pop($stack);
                } elseif (!$hasAbsolutePrefix) {
                    $stack[] = '..';
                }

                continue;
            }

            $stack[] = $part;
        }

        return $stack;
    }

    /** @psalm-taint-specialize */
    private static function normalizeSchemePath(string $path): string
    {
        if (preg_match('/^([a-zA-Z0-9._-]+):\/\/(.*)$/', $path, $matches) !== 1) {
            return $path;
        }

        $scheme = strtolower($matches[1]);
        $location = str_replace('\\', '/', $matches[2]);
        $leadingSlash = str_starts_with($location, '/');

        $parts = preg_split('/\/+/', trim($location, '/'), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return $scheme . '://';
        }

        $normalized = implode('/', self::normalizePathParts($location, true));
        if ($leadingSlash && $normalized !== '') {
            $normalized = '/' . $normalized;
        }

        return $scheme . '://' . $normalized;
    }

    /** @psalm-taint-specialize */
    private static function normalizeUncached(string $path): string
    {
        if ($path === '') {
            return '';
        }

        if (self::hasScheme($path)) {
            return self::normalizeSchemePath($path);
        }

        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        [$prefix, $relativePath] = self::extractPathPrefix($path);
        $stack = self::normalizePathParts($relativePath, $prefix !== '');

        return self::buildNormalizedPath($prefix, $stack);
    }
}
