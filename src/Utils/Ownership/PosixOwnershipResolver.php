<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Utils\Ownership;

final class PosixOwnershipResolver implements OwnershipResolverInterface
{
    /**
     * Get the username of the user who last modified the file.
     *
     * @param string $path The file path.
     * @return string|null The username, or null if the file doesn't exist.
     */
    #[\Override]
    public function getLastModifiedBy(string $path): ?string
    {
        if (!file_exists($path)) {
            return null;
        }

        $ownerId = fileowner($path);
        if ($ownerId === false) {
            return null;
        }

        $ownerInfo = posix_getpwuid($ownerId);

        return is_array($ownerInfo) ? $ownerInfo['name'] : null;
    }

    /**
     * Get ownership details for a file.
     *
     * @param string $path The file path.
     * @return array{owner: ?string, group: ?string}|null Array with 'owner' and 'group' keys, or null if the file doesn't exist.
     */
    #[\Override]
    public function getOwnershipDetails(string $path): ?array
    {
        if (!file_exists($path)) {
            return null;
        }

        $ownerId = fileowner($path);
        $groupId = filegroup($path);
        if ($ownerId === false || $groupId === false) {
            return null;
        }

        $ownerInfo = posix_getpwuid($ownerId);
        $groupInfo = posix_getgrgid($groupId);
        $owner = is_array($ownerInfo) ? $ownerInfo['name'] : null;
        $group = is_array($groupInfo) ? $groupInfo['name'] : null;

        return compact('owner', 'group');
    }
}
