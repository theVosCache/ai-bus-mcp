<?php

declare(strict_types=1);

namespace App\Aibus\Skill;

use Illuminate\Support\Facades\File;
use RuntimeException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Writes the small aibus skill (a pointer to the full skill on the MCP server) where each AI reads skills (config
 * aibus.skills), and removes it again. Only replaces or removes a
 * file that aibus wrote itself (it carries SkillText::MARKER).
 */
final readonly class SkillInstaller
{
    public function __construct(private SkillText $text = new SkillText) {}

    /**
     * @return list<string> the AIs aibus knows a skill place for
     */
    public static function ais(): array
    {
        return array_keys((array) config('aibus.skills'));
    }

    public static function path(string $ai): string
    {
        $relative = (string) (config('aibus.skills')[$ai] ?? throw new RuntimeException("aibus does not know where {$ai} reads skills. Known: ".implode(', ', self::ais()).'.'));
        $home = rtrim((string) config('aibus.user_home'), DIRECTORY_SEPARATOR);

        return $home.DIRECTORY_SEPARATOR.$relative;
    }

    /**
     * @return string what happened: written, unchanged
     *
     * @throws RuntimeException when a file is there that aibus did not write
     */
    public function install(string $ai): string
    {
        StandardCopy::sync();

        $path = self::path($ai);
        $contents = $this->text->wrapperFile();

        if (is_file($path)) {
            $current = (string) file_get_contents($path);
            throw_unless(str_contains($current, SkillText::MARKER), RuntimeException::class, "{$path} is there and was not written by aibus; it is left alone.");
            if ($current === $contents) {
                return 'unchanged';
            }
        }

        // A skill is meant to be read (the package's default is private).
        AtomicFile::ensureDirectory(dirname($path), 0755);
        AtomicFile::write($path, $contents, 0644);

        return 'written';
    }

    /**
     * @return string what happened: removed, absent
     *
     * @throws RuntimeException when the file was not written by aibus
     */
    public function uninstall(string $ai): string
    {
        $path = self::path($ai);
        if (! is_file($path)) {
            return 'absent';
        }
        throw_unless(str_contains((string) file_get_contents($path), SkillText::MARKER), RuntimeException::class, "{$path} was not written by aibus; it is left alone.");

        File::delete($path);
        $folder = dirname($path);
        if (is_dir($folder) && count(scandir($folder)) === 2) {
            rmdir($folder);
        }

        return 'removed';
    }
}
