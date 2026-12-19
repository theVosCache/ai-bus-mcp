<?php

declare(strict_types=1);

namespace App\Aibus\Skill;

use App\Aibus\Support\Disks;
use InvalidArgumentException;

/**
 * The message standard as aibus ships it (resources/standard/<version>, on the internal disk).
 */
final class Standard
{
    public const int LATEST = 1;

    /**
     * @return array<string, string> the type files by name (without .md), sorted
     */
    public static function typeFiles(int $version = self::LATEST): array
    {
        $disk = Disks::internal();
        $files = [];
        foreach ($disk->files("standard/v{$version}/types") as $path) {
            $files[basename($path, '.md')] = (string) $disk->get($path);
        }
        ksort($files);

        return $files;
    }

    /**
     * The whole standard as one text: the overview, then every type file.
     */
    public static function text(int $version = self::LATEST): string
    {
        $disk = Disks::internal();
        throw_unless($disk->exists("standard/v{$version}/README.md"), InvalidArgumentException::class, "aibus has no standard version {$version}.");

        return trim((string) $disk->get("standard/v{$version}/README.md"))."\n\n".implode("\n\n", array_map(trim(...), self::typeFiles($version)))."\n";
    }
}
