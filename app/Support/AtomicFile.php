<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Writes a file through a temporary file and a rename, so a reader never sees half a file.
 */
final class AtomicFile
{
    public static function write(string $path, string $contents, int $mode = 0644): void
    {
        $folder = dirname($path);
        if (! is_dir($folder) && ! mkdir($folder, 0755, true) && ! is_dir($folder)) {
            throw new RuntimeException("Cannot create {$folder}.");
        }

        $temporary = $folder.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException("Cannot write {$path}.");
        }
        chmod($temporary, $mode);

        if (! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Cannot write {$path}.");
        }
    }
}
