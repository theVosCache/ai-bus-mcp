<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Bus\Storage\Database;
use App\Aibus\Support\ShellEnvironment;
use TheVosCache\McpSuite\Common\Setup\EnvFile;

/**
 * How the user wants `aibus tui` to look on this computer, kept in the same .env as the other settings: whether Open and
 * Closed show their items as a table or as cards. Nothing saved means the table, which is what people had before there was a
 * choice; the first `aibus setup` saves the cards.
 */
final class TuiSettings
{
    public const string ITEMS = 'AIBUS_TUI_ITEMS';

    public const string TABLE = 'table';

    public const string CARDS = 'cards';

    public static function showsCards(): bool
    {
        return config('aibus.tui_items') === self::CARDS;
    }

    /**
     * Counts at once in this process, and the next time when it is saved.
     */
    public static function showItemsAs(string $style): void
    {
        config(['aibus.tui_items' => $style]);

        $file = self::envFile();
        $values = [self::ITEMS => $style];
        $inUse = app()->environmentFilePath();
        if (! is_file($file) && $inUse !== $file) {
            // This home still uses the .env of an older place (LegacyEnvironment). From now on it has its own, so that one needs everything.
            $values = [...EnvFile::read($inUse), ...$values];
        }
        EnvFile::write($file, $values);
    }

    /**
     * Whether the shell sets it: that wins from what is saved, the next time.
     */
    public static function isSetInShell(): bool
    {
        return ShellEnvironment::has(self::ITEMS);
    }

    /**
     * Saves the cards for who starts with aibus now. Called by setup before the server makes the database: with a database aibus
     * was used before, and with a choice in the .env there is nothing to decide (also when a first setup failed halfway).
     */
    public static function startWithCards(): void
    {
        $file = self::envFile();
        if (! is_file(config('aibus.home').DIRECTORY_SEPARATOR.Database::FILE) && ! isset(EnvFile::read($file)[self::ITEMS])) {
            EnvFile::write($file, [self::ITEMS => self::CARDS]);
        }
    }

    private static function envFile(): string
    {
        return (string) resolve('mcp-suite-common.env_file');
    }
}
