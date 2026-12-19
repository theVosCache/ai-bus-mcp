<?php

declare(strict_types=1);

namespace App\Aibus\Lifecycle;

use Illuminate\Contracts\Foundation\Application;

/**
 * aibus 0.4.0 read and wrote its settings (and the setup flag) in ~/.ai-bus/.env, also when AIBUS_HOME moved its data
 * elsewhere. On the packages the PHAR reads the .env in the home itself. So when a custom home has no .env yet and the
 * old one is there, aibus reads the old one (an upgraded launchd agent then still starts), and the next `aibus setup`
 * writes the home's own .env, with those values as its defaults.
 */
final class LegacyEnvironment
{
    public const string FOLDER = '.ai-bus';

    /**
     * @param  string|null  $home  the home in use (from PharEnvironment); null in a checkout
     * @param  string|null  $userHome  the user's home folder
     * @return bool whether the old .env is read
     */
    public static function apply(Application $app, ?string $home, ?string $userHome): bool
    {
        if ($home === null || $userHome === null) {
            return false;
        }
        $legacy = rtrim($userHome, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::FOLDER;
        if (rtrim($home, DIRECTORY_SEPARATOR) === $legacy || is_file($home.DIRECTORY_SEPARATOR.'.env') || ! is_file($legacy.DIRECTORY_SEPARATOR.'.env')) {
            return false;
        }

        $app->useEnvironmentPath($legacy);
        // setup writes the home's own .env (the common package binds its own only when the tool has not).
        $app->instance('mcp-suite-common.env_file', $home.DIRECTORY_SEPARATOR.'.env');

        return true;
    }
}
