<?php

declare(strict_types=1);

namespace App\Aibus\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The two filesystem disks: `internal` (what aibus ships, under resources/, inside the PHAR in a build; only read
 * from) and `home` (the home folder, config aibus.home). Built on demand so they follow the current config.
 */
final class Disks
{
    public static function internal(): Filesystem
    {
        return Storage::build(['driver' => 'local', 'root' => base_path('resources')]);
    }

    public static function home(): Filesystem
    {
        return Storage::build(['driver' => 'local', 'root' => (string) config('aibus.home')]);
    }
}
