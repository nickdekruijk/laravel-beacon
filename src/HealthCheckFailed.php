<?php

namespace NickDeKruijk\Beacon;

use RuntimeException;

/**
 * Thrown on /up when a health check failed, so Laravel answers 500 and reports it.
 */
class HealthCheckFailed extends RuntimeException
{
    /**
     * @param  array<string, string>  $failed  what went wrong, by check
     */
    public static function because(array $failed): self
    {
        $lines = array_map(fn (string $check, string $problem) => "{$check}: {$problem}", array_keys($failed), $failed);

        return new self('Health check failed. '.implode(' ', $lines));
    }
}
