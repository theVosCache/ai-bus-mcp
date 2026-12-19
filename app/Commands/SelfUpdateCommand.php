<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Bus\BusException;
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
        $target = realpath($phar) ?: $phar;
        // Where the user may not write (such as /usr/local/bin), the update is made on a copy in a private temporary
        // folder, and only the last step, putting it in place, runs with sudo. aibus itself never runs as root.
        $withSudo = ! is_writable($target) || ! is_writable(dirname($target));
        $work = $withSudo ? $this->copyToTemp($target) : $target;
        if ($work === null) {
            $this->error('aibus was not updated: it could not make a temporary copy of itself.');

            return self::FAILURE;
        }

        try {
            $updater = new Updater($work, false);
            $updater->setStrategyObject($strategy);
            $this->line('Looking for a new release of aibus…');

            if (! $updater->hasUpdate()) {
                $this->removeTemp($withSudo, $work);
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
            $this->removeTemp($withSudo, $work);
            $this->error('aibus was not updated: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($withSudo) {
            // The running PHAR is still the old one, so this may still load code; sudo swaps it as the last step.
            $this->line('You cannot write '.dirname($target).', so sudo puts the new aibus there (it may ask your password).');
            if (! $this->installWithSudo($work, $target)) {
                $this->error("aibus was not updated: sudo did not put it in place. The new version is downloaded and checked; to install it yourself:\n  sudo install -m 0755 {$work} {$target}");

                return self::FAILURE;
            }
            $this->removeTemp(true, $work);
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
     * A copy of the running PHAR in a new temporary folder only the user can read, to update there.
     */
    private function copyToTemp(string $target): ?string
    {
        $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aibus-update-'.bin2hex(random_bytes(6));
        if (! @mkdir($folder, 0700) || ! @copy($target, $folder.DIRECTORY_SEPARATOR.basename($target))) {
            return null;
        }
        $copy = $folder.DIRECTORY_SEPARATOR.basename($target);
        chmod($copy, 0755);

        return $copy;
    }

    /**
     * Removes the temporary folder of copyToTemp (only PHP's own functions: this also runs after the swap).
     */
    private function removeTemp(bool $withSudo, string $work): void
    {
        if (! $withSudo) {
            return;
        }
        foreach (glob(dirname($work).DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(dirname($work));
    }

    /**
     * Puts the updated copy in place with sudo, in the terminal so sudo can ask the password: the old one is kept as
     * <name>-old.phar next to it, the new one is moved over it in one step.
     */
    private function installWithSudo(string $new, string $target): bool
    {
        $script = 'cp -p "$1" "$2" && cp "$3" "$1.new" && chmod 0755 "$1.new" && mv -f "$1.new" "$1"';
        $backup = dirname($target).DIRECTORY_SEPARATOR.basename($target, '.phar').'-old.phar';
        $process = proc_open(['sudo', 'sh', '-c', $script, 'sh', $target, $backup, $new], [STDIN, STDOUT, STDERR], $pipes);

        return is_resource($process) && proc_close($process) === 0;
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
