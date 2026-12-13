<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusDefaultCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:default {name : The bus name}';

    protected $description = 'Make a bus the default';

    public function handle(): int
    {
        if ($this->request('bus.default', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }

        $this->info('The default bus is now '.$this->argument('name').'.');

        return self::SUCCESS;
    }
}
