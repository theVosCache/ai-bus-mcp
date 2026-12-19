<?php

declare(strict_types=1);

namespace App\Commands;

use App\Support\Launchd;
use Illuminate\Support\Facades\File;
use LaravelZero\Framework\Commands\Command;

class ServiceUninstallCommand extends Command
{
    protected $signature = 'service:uninstall';

    protected $description = 'Stop the aibus launchd service and remove it';

    public function handle(Launchd $launchd): int
    {
        $path = Launchd::plistPath();
        $launchd->launchctl(['bootout', $launchd->domain().'/'.Launchd::LABEL]);

        if (is_file($path)) {
            File::delete($path);
            $this->info("Removed the launchd service ({$path}).");
        } else {
            $this->line('The launchd service was not installed.');
        }

        return self::SUCCESS;
    }
}
