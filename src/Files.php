<?php

declare(strict_types=1);

namespace Crab\Build;

/**
 * The files of a folder, and removing one.
 *
 * @internal
 */
final class Files
{
    /**
     * Every file below a folder, by its path in it.
     *
     * @param (\Closure(string): bool)|null $enter Whether to take a file or go into a folder, asked with its path.
     * @return \Generator<string, \SplFileInfo>
     */
    public static function in(string $directory, ?\Closure $enter = null): \Generator
    {
        $length = strlen($directory) + 1;
        $files = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
        if ($enter !== null) {
            $files = new \RecursiveCallbackFilterIterator($files, static fn(\SplFileInfo $file): bool => $enter(substr(
                $file->getPathname(),
                $length,
            )));
        }
        foreach (new \RecursiveIteratorIterator($files) as $file) {
            yield substr($file->getPathname(), $length) => $file;
        }
    }

    /**
     * Removes a file or a folder and all in it; a link is removed, not followed.
     */
    public static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            self::remove("{$path}/{$name}");
        }
        @rmdir($path);
    }
}
