<?php

declare(strict_types=1);

namespace App\Aibus\Skill;

use App\Aibus\Support\Disks;

/**
 * Copies the shipped standard (internal disk) to `standard/` in the home folder, so agents can read it as files.
 * The folder belongs to aibus: a changed shipped text replaces the copy.
 */
final class StandardCopy
{
    public static function folder(int $version = Standard::LATEST): string
    {
        return rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR)."/standard/v{$version}/";
    }

    /**
     * @return int the number of files written
     */
    public static function sync(): int
    {
        $internal = Disks::internal();
        $home = Disks::home();
        $written = 0;

        foreach ($internal->allFiles('standard') as $path) {
            $text = (string) $internal->get($path);
            if (! $home->exists($path) || $home->get($path) !== $text) {
                // Written next to it, then moved over it: a reader never sees half a file.
                $temporary = $path.'.tmp-'.bin2hex(random_bytes(4));
                $home->put($temporary, $text);
                $home->move($temporary, $path);
                $written++;
            }
        }

        return $written;
    }
}
