<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusRemoveCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:remove {name : The bus name}';

    protected $description = 'Remove a bus with everything on it';

    public function handle(): int
    {
        if ($this->request('bus.remove', ['name' => $this->argument('name')]) === null) {
            return self::FAILURE;
        }

        $this->info('Removed bus '.$this->argument('name').'.');

        return self::SUCCESS;
    }
}
