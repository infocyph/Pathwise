<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\FileManager;

use Infocyph\Pathwise\Exceptions\PolicyViolationException;
use Infocyph\Pathwise\Results\SymlinkStatus;
use Infocyph\Pathwise\Utils\PathHelper;

final readonly class SafeSymlinkManager
{
    private string $linkRoot;

    private string $linkRootAlias;

    private string $targetRoot;

    private string $targetRootAlias;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(string $linkRoot, string $targetRoot)
    {
        $this->linkRoot = $this->canonicalRoot($linkRoot, 'Symlink root');
        $this->linkRootAlias = $this->configuredRootPath($linkRoot, $this->linkRoot);
        $this->targetRoot = $this->canonicalRoot($targetRoot, 'Symlink target root');
        $this->targetRootAlias = $this->configuredRootPath($targetRoot, $this->targetRoot);
    }

    /**
     * Create a symlink without replacing an existing path.
     *
     * Relative link paths are resolved below the configured link root and
     * relative target paths are resolved below the configured target root.
     *
     * @throws PolicyViolationException
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function create(
        string $link,
        string $target,
        bool $createTargetDirectory = false,
        int $directoryPermissions = 0775,
    ): bool {
        $this->assertDirectoryPermissions($directoryPermissions);
        $link = $this->resolveLinkPath($link, true);
        $target = $this->resolveTargetPath($target);

        if (is_link($link)) {
            if (!$this->linkMatchesTarget($link, $target)) {
                throw new PolicyViolationException(sprintf('A different symbolic link already exists at "%s".', $link));
            }

            $this->prepareTarget($target, $createTargetDirectory, $directoryPermissions);

            return false;
        }
        if (file_exists($link)) {
            throw new PolicyViolationException(sprintf('A file or directory already exists at "%s".', $link));
        }

        $target = $this->prepareTarget($target, $createTargetDirectory, $directoryPermissions);
        if ($this->createNativeSymlink($target, $link)) {
            return true;
        }

        return $this->resolveConcurrentCreate($link, $target);
    }

    /**
     * Remove a symlink only when it still points to the expected target.
     *
     * @throws PolicyViolationException|\RuntimeException
     * @throws \InvalidArgumentException
     */
    public function remove(string $link, string $expectedTarget): bool
    {
        $link = $this->resolveLinkPath($link, true);
        $expectedTarget = $this->resolveExpectedTarget($expectedTarget);

        if (!is_link($link)) {
            if (file_exists($link)) {
                throw new PolicyViolationException(sprintf('Refusing to remove non-symbolic path "%s".', $link));
            }

            return false;
        }
        if (!$this->linkMatchesTarget($link, $expectedTarget)) {
            throw new PolicyViolationException(sprintf(
                'Refusing to remove symbolic link "%s" because its current target does not match the expected target.',
                $link,
            ));
        }
        if (!$this->removeNativeSymlink($link)) {
            throw new \RuntimeException(sprintf('Unable to remove symbolic link "%s".', $link));
        }

        return true;
    }

    /**
     * Inspect a symlink without changing it.
     *
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function status(string $link, string $expectedTarget): SymlinkStatus
    {
        $link = $this->resolveLinkPath($link, false);
        $expectedTarget = $this->resolveExpectedTarget($expectedTarget);
        $linked = is_link($link);
        $exists = $linked || file_exists($link);
        $resolved = $linked ? $this->canonicalPath($link) : false;
        $broken = $linked && ($resolved === false || !file_exists($resolved));

        return new SymlinkStatus(
            link: $link,
            target: $expectedTarget,
            exists: $exists,
            linked: $linked,
            matches: $linked && $this->linkMatchesTarget($link, $expectedTarget),
            broken: $broken,
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertDirectoryPermissions(int $permissions): void
    {
        if ($permissions < 0 || $permissions > 0777) {
            throw new \InvalidArgumentException('Directory permissions must be between 0000 and 0777.');
        }
    }

    /**
     * @throws PolicyViolationException
     */
    private function assertInside(string $path, string $root, string $label, bool $allowRoot = true): void
    {
        $pathKey = $this->comparisonKey($path);
        $rootKey = $this->comparisonKey($root);
        if ($pathKey === $rootKey) {
            if ($allowRoot) {
                return;
            }

            throw new PolicyViolationException(sprintf('%s must remain below "%s".', $label, $root));
        }
        if (str_starts_with($pathKey, $this->rootPrefix($rootKey))) {
            return;
        }

        throw new PolicyViolationException(sprintf('%s must remain inside "%s".', $label, $root));
    }

    /**
     * @throws PolicyViolationException
     */
    private function canonicalExistingTarget(string $target): string
    {
        $resolved = $this->canonicalPath($target);
        if ($resolved === false) {
            throw new PolicyViolationException(sprintf('Symlink target does not resolve: %s', $target));
        }

        $resolved = $this->nativePath($resolved);
        $this->assertInside($resolved, $this->targetRoot, 'Symlink target');

        return $resolved;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function canonicalRoot(string $root, string $label): string
    {
        $root = trim($root);
        if ($root === '' || str_contains($root, "\0") || PathHelper::hasScheme($root)) {
            throw new \InvalidArgumentException($label . ' must be a non-empty local filesystem path.');
        }

        $resolved = $this->canonicalPath($root);
        if ($resolved === false || !is_dir($resolved)) {
            throw new \InvalidArgumentException($label . ' must reference an existing directory.');
        }

        return $this->nativePath($resolved);
    }

    private function canonicalPath(string $path): string|false
    {
        $resolved = realpath($path);
        // Windows can return a link's stored 8.3 target spelling on the first resolution.
        if (PHP_OS_FAMILY === 'Windows' && $resolved !== false) {
            return realpath($resolved);
        }

        return $resolved;
    }

    private function comparisonKey(string $path): string
    {
        $key = PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $this->nativePath($path)) : $this->nativePath($path);
        if ($key !== '/' && preg_match('/^[A-Za-z]:\/$/', $key) !== 1) {
            $key = rtrim($key, '/');
        }

        return PHP_OS_FAMILY === 'Windows' ? strtolower($key) : $key;
    }

    private function configuredRootPath(string $configured, string $canonical): string
    {
        $configured = trim($configured);

        return PathHelper::isAbsolute($configured) ? $this->nativePath($configured) : $canonical;
    }

    private function createNativeSymlink(string $target, string $link): bool
    {
        return $this->runSilently(static fn(): bool => symlink($target, $link)) === true;
    }

    private function linkMatchesTarget(string $link, string $target): bool
    {
        $resolvedLink = $this->canonicalPath($link);
        $resolvedTarget = $this->canonicalPath($target);
        if ($resolvedLink !== false && $resolvedTarget !== false) {
            return $this->samePath($resolvedLink, $resolvedTarget);
        }

        $rawTarget = readlink($link);
        if (!is_string($rawTarget) || !PathHelper::isAbsolute($rawTarget)) {
            return false;
        }

        return $this->samePath($rawTarget, $target);
    }

    private function nativePath(string $path): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return str_replace('/', '\\', $path);
        }

        return $path;
    }

    /**
     * @throws PolicyViolationException
     */
    private function nearestExistingAncestor(string $path): string
    {
        $ancestor = $path;
        while (!file_exists($ancestor) && !is_link($ancestor)) {
            $parent = dirname($ancestor);
            if ($parent === $ancestor) {
                throw new PolicyViolationException(sprintf('Path has no existing ancestor: %s', $path));
            }

            $ancestor = $parent;
        }

        return $ancestor;
    }

    /**
     * @throws \RuntimeException|PolicyViolationException
     */
    private function prepareTarget(string $target, bool $createDirectory, int $permissions): string
    {
        if (file_exists($target) || is_link($target)) {
            return $this->canonicalExistingTarget($target);
        }
        if (!$createDirectory) {
            throw new \RuntimeException(sprintf('Symlink target does not exist: %s', $target));
        }

        $ancestor = $this->canonicalPath($this->nearestExistingAncestor($target));
        if ($ancestor === false) {
            throw new PolicyViolationException(sprintf('Unable to resolve symlink target ancestor: %s', $target));
        }
        $this->assertInside($ancestor, $this->targetRoot, 'Symlink target ancestor');

        $created = $this->runSilently(static fn(): bool => mkdir($target, $permissions, true));
        if (!$created && !is_dir($target)) {
            throw new \RuntimeException(sprintf('Unable to create symlink target directory "%s".', $target));
        }

        return $this->canonicalExistingTarget($target);
    }

    private function removeNativeSymlink(string $link): bool
    {
        if ($this->runSilently(static fn(): bool => unlink($link)) === true) {
            return true;
        }

        return $this->runSilently(static fn(): bool => rmdir($link)) === true;
    }

    /**
     * @throws \InvalidArgumentException|PolicyViolationException
     */
    private function resolveCandidate(string $path, string $root, string $alias, string $label, bool $allowRoot): string
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, "\0") || PathHelper::hasScheme($path)) {
            throw new \InvalidArgumentException($label . ' must be a non-empty local filesystem path.');
        }
        if (preg_match('~(?:^|[\\\\/])\.\.(?:[\\\\/]|$)~', $path) === 1) {
            throw new PolicyViolationException($label . ' cannot contain parent-directory traversal.');
        }

        if (PHP_OS_FAMILY === 'Windows' && preg_match('~^(?:[A-Za-z]:|[\\\\/])~', $path) === 1 && !PathHelper::isAbsolute($path)) {
            throw new PolicyViolationException($label . ' must use an absolute or root-relative path.');
        }

        $candidate = PathHelper::isAbsolute($path)
            ? $this->nativePath($path)
            : rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->nativePath($path);
        $aliasKey = $this->comparisonKey($alias);
        $candidateKey = $this->comparisonKey($candidate);
        if (!$this->samePath($alias, $root) && ($candidateKey === $aliasKey || str_starts_with($candidateKey, $this->rootPrefix($aliasKey)))) {
            clearstatcache(true, $alias);
            $resolvedAlias = $this->canonicalPath($alias);
            if ($resolvedAlias === false || !$this->samePath($resolvedAlias, $root)) {
                throw new PolicyViolationException($label . ' configured root alias changed.');
            }
            $suffix = substr($candidate, strlen(rtrim($alias, DIRECTORY_SEPARATOR)));
            $candidate = rtrim($root, DIRECTORY_SEPARATOR) . $suffix;
        }
        $this->assertInside($candidate, $root, $label, $allowRoot);

        return $candidate;
    }

    /**
     * @throws PolicyViolationException|\RuntimeException
     */
    private function resolveConcurrentCreate(string $link, string $target): bool
    {
        if (is_link($link) && $this->linkMatchesTarget($link, $target)) {
            return false;
        }
        if (is_link($link) || file_exists($link)) {
            throw new PolicyViolationException(sprintf('A different path appeared at symbolic link "%s".', $link));
        }

        throw new \RuntimeException(sprintf('Unable to create symbolic link "%s".', $link));
    }

    /**
     * @throws PolicyViolationException
     * @throws \InvalidArgumentException
     */
    private function resolveExpectedTarget(string $target): string
    {
        $target = $this->resolveTargetPath($target);
        if (file_exists($target) || is_link($target)) {
            return $this->canonicalExistingTarget($target);
        }

        return $target;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function resolveLinkPath(string $link, bool $requireParent): string
    {
        $link = $this->resolveCandidate($link, $this->linkRoot, $this->linkRootAlias, 'Symlink path', false);
        $parent = $this->canonicalPath(dirname($link));
        if ($parent === false) {
            if (!$requireParent && !is_link($link) && !file_exists($link)) {
                return $link;
            }

            throw new \RuntimeException(sprintf('Symlink parent does not exist: %s', dirname($link)));
        }

        $parent = $this->nativePath($parent);
        $this->assertInside($parent, $this->linkRoot, 'Symlink parent');
        $link = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($link);
        $this->assertInside($link, $this->linkRoot, 'Symlink path', false);

        return $link;
    }

    /**
     * @throws \InvalidArgumentException|PolicyViolationException
     */
    private function resolveTargetPath(string $target): string
    {
        return $this->resolveCandidate($target, $this->targetRoot, $this->targetRootAlias, 'Symlink target', true);
    }

    private function rootPrefix(string $root): string
    {
        return str_ends_with($root, '/') ? $root : $root . '/';
    }

    private function runSilently(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private function samePath(string $left, string $right): bool
    {
        return $this->comparisonKey($left) === $this->comparisonKey($right);
    }
}
