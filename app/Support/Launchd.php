<?php

declare(strict_types=1);

namespace App\Support;

use Phar;
use Symfony\Component\Process\Process;

/**
 * The launchd user agent that keeps the aibus server running (macOS): a plist in ~/Library/LaunchAgents, loaded with
 * launchctl.
 */
class Launchd
{
    public const LABEL = 'nl.thevoscache.aibus';

    public static function plistPath(): string
    {
        return rtrim((string) config('aibus.user_home'), DIRECTORY_SEPARATOR).'/Library/LaunchAgents/'.self::LABEL.'.plist';
    }

    /**
     * The command launchd runs: the PHAR itself, or php with this checkout's aibus.
     *
     * @return list<string>
     */
    public static function program(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [$phar, 'serve:start'] : [PHP_BINARY, base_path('aibus'), 'serve:start'];
    }

    public static function plist(): string
    {
        $arguments = implode('', array_map(fn (string $argument) => "\n        <string>".htmlspecialchars($argument, ENT_XML1).'</string>', self::program()));
        $home = htmlspecialchars((string) config('aibus.home'), ENT_XML1);
        $log = htmlspecialchars(rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR).'/serve.log', ENT_XML1);
        $label = self::LABEL;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>Label</key>
                <string>{$label}</string>
                <key>ProgramArguments</key>
                <array>{$arguments}
                </array>
                <key>EnvironmentVariables</key>
                <dict>
                    <key>AIBUS_HOME</key>
                    <string>{$home}</string>
                </dict>
                <key>RunAtLoad</key>
                <true/>
                <key>KeepAlive</key>
                <true/>
                <key>StandardOutPath</key>
                <string>{$log}</string>
                <key>StandardErrorPath</key>
                <string>{$log}</string>
            </dict>
            </plist>

            XML;
    }

    /**
     * @param  list<string>  $arguments
     * @return array{0: int, 1: string} the exit code and output
     */
    public function launchctl(array $arguments): array
    {
        $process = new Process(['launchctl', ...$arguments]);
        $process->run();

        return [(int) $process->getExitCode(), trim($process->getOutput().$process->getErrorOutput())];
    }

    /**
     * Whether launchd is there to run the service: macOS only.
     */
    public function supported(): bool
    {
        return PHP_OS_FAMILY === 'Darwin';
    }

    public function domain(): string
    {
        return 'gui/'.(function_exists('posix_getuid') ? posix_getuid() : (int) getmyuid());
    }
}
