<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusAddCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:add {name : The bus name}';

    protected $description = 'Add a local bus';

    public function handle(): int
    {
        if ($this->request('bus.add', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }

        $this->info('Added bus '.$this->argument('name').'.');

        return self::SUCCESS;
    }
}
