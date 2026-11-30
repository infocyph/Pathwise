<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\StreamHandler;

use finfo;
use Infocyph\Pathwise\Exceptions\DownloadException;
use Infocyph\Pathwise\Exceptions\FileNotFoundException;
use Infocyph\Pathwise\Results\PublicFileResolution;
use Infocyph\Pathwise\Security\LocalPathContainment;
use Infocyph\Pathwise\Utils\PathHelper;

final class PublicFileResolver
{
    private ?finfo $mimeDetector = null;

    /**
     * @throws DownloadException|FileNotFoundException
     * @throws \InvalidArgumentException
     */
    public function resolve(
        string $trustedRoot,
        string $relativePath,
        PublicFileSymlinkPolicy $symlinkPolicy = PublicFileSymlinkPolicy::REJECT,
    ): PublicFileResolution {
        $root = $this->resolveTrustedRoot($trustedRoot);
        $relative = $this->normalizeRelativePath($relativePath);
        $candidate = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if ($symlinkPolicy === PublicFileSymlinkPolicy::REJECT && $this->containsSymbolicLink($root, $relative)) {
            throw new DownloadException('Public-file resolution rejected a symbolic link.');
        }

        $canonical = realpath($candidate);
        if (!is_string($canonical) || !is_file($canonical)) {
            throw new FileNotFoundException("Public file not found: {$relative}.");
        }
        if (!LocalPathContainment::isSameOrDescendant($root, $canonical)) {
            throw new DownloadException('Public-file path escaped the trusted root.');
        }

        $rechecked = $this->recheckCanonical($root, $relative, $candidate, $canonical, $symlinkPolicy);

        clearstatcache(true, $rechecked);
        $size = filesize($rechecked);
        $lastModified = filemtime($rechecked);
        if (!is_int($size) || !is_int($lastModified)) {
            throw new DownloadException('Unable to read public-file metadata.');
        }

        $mimeType = ($this->mimeDetector ??= new finfo(FILEINFO_MIME_TYPE))->file($rechecked);
        $mimeType = is_string($mimeType) && $mimeType !== '' ? $mimeType : 'application/octet-stream';

        return new PublicFileResolution(
            path: $rechecked,
            relativePath: $relative,
            mimeType: $mimeType,
            size: $size,
            lastModified: $lastModified,
        );
    }

    /**
     * @throws DownloadException
     */
    private function assertWindowsLocalSegment(string $segment): void
    {
        if (
            PHP_OS_FAMILY === 'Windows'
            && (
                str_contains($segment, ':')
                || str_ends_with($segment, '.')
                || str_ends_with($segment, ' ')
                || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\\..*)?$/iD', $segment) === 1
            )
        ) {
            throw new DownloadException('Unsafe Windows public-file path segment.');
        }
    }

    private function containsSymbolicLink(string $root, string $relativePath): bool
    {
        $candidate = $root;
        foreach (explode('/', $relativePath) as $segment) {
            $candidate .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws DownloadException
     */
    private function normalizeRelativePath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || PathHelper::hasScheme($path)) {
            throw new DownloadException('Public-file path must be a non-empty relative filesystem path.');
        }

        $normalized = str_replace('\\', '/', $path);
        if (
            str_starts_with($normalized, '/')
            || str_starts_with($normalized, '//')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1
        ) {
            throw new DownloadException('Public-file path must be relative to the trusted root.');
        }

        $segments = [];
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new DownloadException('Public-file traversal is not allowed.');
            }

            $this->assertWindowsLocalSegment($segment);
            $segments[] = $segment;
        }

        if ($segments === []) {
            throw new DownloadException('Public-file path must identify a file below the trusted root.');
        }

        return implode('/', $segments);
    }

    /**
     * @throws DownloadException
     */
    private function recheckCanonical(
        string $root,
        string $relative,
        string $candidate,
        string $canonical,
        PublicFileSymlinkPolicy $symlinkPolicy,
    ): string {
        clearstatcache(true, $candidate);
        $rechecked = realpath($candidate);
        if (
            !is_string($rechecked)
            || $rechecked !== $canonical
            || !is_file($rechecked)
            || !LocalPathContainment::isSameOrDescendant($root, $rechecked)
        ) {
            throw new DownloadException('Public file changed during trust resolution.');
        }
        if ($symlinkPolicy === PublicFileSymlinkPolicy::REJECT && $this->containsSymbolicLink($root, $relative)) {
            throw new DownloadException('Public-file resolution rejected a symbolic link.');
        }

        return $rechecked;
    }

    /**
     * @throws DownloadException
     */
    private function resolveTrustedRoot(string $root): string
    {
        if ($root === '' || str_contains($root, "\0") || PathHelper::hasScheme($root)) {
            throw new DownloadException('Trusted public root must be an existing local directory.');
        }

        $canonical = realpath($root);
        if (!is_string($canonical) || !is_dir($canonical)) {
            throw new DownloadException('Trusted public root must be an existing local directory.');
        }

        return $canonical;
    }
}
