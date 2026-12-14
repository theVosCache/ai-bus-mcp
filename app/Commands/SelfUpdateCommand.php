<?php

declare(strict_types=1);

namespace App\Commands;

use App\Bus\BusException;
use App\Client\ServerClient;
use App\Updater\GithubReleaseStrategy;
use Humbug\SelfUpdate\Updater;
use LaravelZero\Framework\Commands\Command;
use Phar;
use RuntimeException;
use Throwable;

/**
 * Replaces Laravel Zero's self-update (removed in config/commands.php). Once the PHAR on disk is swapped, nothing more
 * can be loaded from it: PHP still reads the new file with the old one's layout ("zlib: data error"). So this command
 * prepares everything it needs first, and after the swap only stops the server through a connection that already
 * ran, prints with fwrite and exits.
 */
class SelfUpdateCommand extends Command
{
    protected $signature = 'self-update';

    protected $description = 'Update aibus to the latest release on GitHub';

    public function handle(GithubReleaseStrategy $strategy): int
    {
        $phar = Phar::running(false);
        if ($phar === '') {
            $this->error('Only the built aibus updates itself. In a checkout, use git pull.');

            return self::FAILURE;
        }

        $local = (string) config('app.version');
        $strategy->setCurrentLocalVersion($local);

        try {
            $updater = new Updater($phar, false);
            $updater->setStrategyObject($strategy);
            $this->line('Looking for a new release of aibus…');

            if (! $updater->hasUpdate()) {
                $latest = $strategy->latestRelease();
                $this->info(match (true) {
                    $latest === null => 'There is no aibus release yet.',
                    $latest === $local => "aibus {$local} is the latest release.",
                    default => "This aibus ({$local}) is newer than the latest release ({$latest}); it stays as it is.",
                });

                return self::SUCCESS;
            }

            $new = (string) $updater->getNewVersion();
            $server = $this->connectedServer();
            $this->line("Downloading aibus {$new}…");
            $updater->update();
        } catch (Throwable $exception) {
            $this->error('aibus was not updated: '.$exception->getMessage());

            return self::FAILURE;
        }

        // The new PHAR is in place. Only code that already ran may run from here on.
        $stopped = false;
        if ($server !== null) {
            try {
                $server->call('server.stop');
                $stopped = true;
            } catch (Throwable) {
                // It stops (and launchd starts the new one) when it next fails to load a class.
            }
        }

        fwrite(STDOUT, "Updated aibus from {$local} to {$new}.\n"
            .($stopped ? "Stopped the aibus server; the next command (or launchd) starts the new version.\n" : '')
            ."Restart your AI sessions, so their aibus MCP processes run the new version too.\n");

        exit(0);
    }

    /**
     * A connection to the running server that has made one call already, so stopping it after the swap loads no new
     * code. Null when no server runs.
     */
    private function connectedServer(): ?ServerClient
    {
        class_exists(BusException::class);
        class_exists(RuntimeException::class);

        try {
            $client = new ServerClient(['client' => 'cli', 'name' => 'aibus self-update'], autostart: false);
            $client->call('status');

            return $client;
        } catch (Throwable) {
            return null;
        }
    }
}
