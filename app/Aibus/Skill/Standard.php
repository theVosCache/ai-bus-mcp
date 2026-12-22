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
    public const int LATEST = 2;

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
     * The version somebody asked for; the newest when they gave none.
     *
     * @throws InvalidArgumentException when aibus does not have it
     */
    public static function version(mixed $asked): int
    {
        if ($asked === null || $asked === '') {
            return self::LATEST;
        }
        $version = filter_var($asked, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($version === null || $version < 1 || $version > self::LATEST) {
            throw new InvalidArgumentException('There is no version '.(is_scalar($asked) ? "'{$asked}' " : 'like that ').'of the message standard. Versions: '.implode(', ', range(1, self::LATEST)).'.');
        }

        return $version;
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
