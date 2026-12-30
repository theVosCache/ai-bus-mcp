<?php

declare(strict_types=1);

namespace App\Aibus\Support;

/**
 * The environment this process was started with, before Laravel put the settings of the .env in it. A server started
 * from here must not inherit those: an inherited value wins from the .env, so it would run with the settings of when
 * this process started, not with the ones that are in the file now.
 */
final class ShellEnvironment
{
    /** @var array<string, string>|null */
    private static ?array $variables = null;

    /**
     * Called in bootstrap/app.php, before the .env is read. Only the first call in a process counts.
     */
    public static function remember(): void
    {
        self::$variables ??= getenv();
    }

    /**
     * Whether a variable was set when this process started, so not by the .env.
     */
    public static function has(string $key): bool
    {
        return isset((self::$variables ?? getenv())[$key]);
    }

    /**
     * Runs something that starts a process, with the environment this process was started with.
     *
     * @param  callable(): void  $start
     */
    public static function during(callable $start): void
    {
        $now = getenv();
        $original = self::$variables ?? $now;
        self::change($now, $original);
        try {
            $start();
        } finally {
            self::change($original, $now);
        }
    }

    /**
     * @param  array<string, string>  $from
     * @param  array<string, string>  $to
     */
    private static function change(array $from, array $to): void
    {
        foreach (array_keys(array_diff_key($from, $to)) as $key) {
            putenv((string) $key);
        }
        foreach (array_diff_assoc($to, $from) as $key => $value) {
            putenv("{$key}={$value}");
        }
    }
}
