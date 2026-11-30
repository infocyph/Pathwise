<?php

declare(strict_types=1);

namespace Infocyph\Pathwise\Native;

use Infocyph\Pathwise\Results\NativeExecutionResult;

/**
 * Legacy bounded runner retained for Pathwise filesystem-native acceleration.
 *
 * @api
 * @deprecated 4.1 Application-level process execution belongs to Runwire.
 */
final class NativeCommandRunner
{
    /** @deprecated 4.1 Application-level executable discovery belongs to Runwire. */
    public static function commandExists(string $command): bool
    {
        return BoundedProcess::commandExists($command);
    }

    /**
     * @param list<string> $command
     * @api
 * @deprecated 4.1 Application-level process execution belongs to Runwire.
     */
    public static function run(
        array $command,
        ?string $workingDirectory = null,
        ?NativeExecutionLimits $limits = null,
    ): NativeExecutionResult {
        return BoundedProcess::run($command, $workingDirectory, $limits);
    }

    public static function supportsBoundedExecution(): bool
    {
        return BoundedProcess::supportsBoundedExecution();
    }
}
