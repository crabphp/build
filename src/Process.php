<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * Runs a program to its end.
 *
 * @internal
 */
final class Process
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env The whole environment it is given.
     * @return array{int, string} Its exit status, and what it wrote to its output and its errors.
     */
    public static function run(array $command, string $directory, array $env): array
    {
        $process = @proc_open(
            $command,
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $directory,
            $env,
        );
        if ($process === false) {
            return [127, "{$command[0]} could not be started."];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), trim($output)];
    }
}
