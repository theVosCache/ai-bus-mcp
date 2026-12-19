<?php

declare(strict_types=1);

namespace App\Commands;

use App\Support\Launchd;
use LaravelZero\Framework\Commands\Command;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

class ServiceInstallCommand extends Command
{
    protected $signature = 'service:install';

    protected $description = 'Run the aibus server as a launchd service: started at login and kept running';

    public function handle(Launchd $launchd): int
    {
        if (! $launchd->supported()) {
            $this->error('service:install uses launchd and works on macOS only. Start it with `aibus serve:start` instead.');

            return self::FAILURE;
        }

        $path = Launchd::plistPath();
        $launchd->launchctl(['bootout', $launchd->domain().'/'.Launchd::LABEL]);
        AtomicFile::ensureDirectory(dirname($path), 0755);
        AtomicFile::write($path, Launchd::plist(), 0644);

        [$code, $output] = $launchd->launchctl(['bootstrap', $launchd->domain(), $path]);
        if ($code !== 0) {
            $this->error("launchctl could not load {$path}: {$output}");

            return self::FAILURE;
        }

        $this->info("The aibus server runs as a launchd service ({$path}).");

        return self::SUCCESS;
    }
}
