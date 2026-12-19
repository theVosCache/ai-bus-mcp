<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Writes a file through a temporary file and a rename, so a reader never sees half a file.
 */
final class AtomicFile
{
    public static function write(string $path, string $contents, int $mode = 0644): void
    {
        $folder = dirname($path);
        throw_if(! is_dir($folder) && ! mkdir($folder, 0755, true) && ! is_dir($folder), RuntimeException::class, "Cannot create {$folder}.");

        $temporary = $folder.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';
        throw_if(file_put_contents($temporary, $contents) === false, RuntimeException::class, "Cannot write {$path}.");
        chmod($temporary, $mode);

        if (! rename($temporary, $path)) {
            File::delete($temporary);
            throw new RuntimeException("Cannot write {$path}.");
        }
    }
}
