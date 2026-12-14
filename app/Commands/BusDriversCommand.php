<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusDriversCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:drivers';

    protected $description = 'List the kinds of remote a bus can live on, with their settings';

    public function handle(): int
    {
        $result = $this->request('remote.drivers');
        if ($result === null) {
            return self::FAILURE;
        }

        foreach ($result['drivers'] as $driver) {
            $this->info($driver['name']);
            $this->line("  {$driver['description']}");
            foreach ($driver['settings'] as $setting) {
                $flags = array_filter([$setting['required'] ? 'required' : 'optional', $setting['secret'] ? 'secret' : null]);
                $this->line("  --set={$setting['key']}=…  ".implode(', ', $flags).": {$setting['description']}");
            }
        }
        $this->line('Put a bus on one: aibus bus:add <name> --remote=<driver> [--set=key=value]');

        return self::SUCCESS;
    }
}
