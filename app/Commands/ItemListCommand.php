<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Tui\BusData;
use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemListCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:list {--bus= : The bus; the default bus when left out} {--type=} {--state=} {--all : Also finished items}';

    protected $description = 'List the items on a bus, newest first';

    public function handle(): int
    {
        $result = $this->request('message.list', ['bus' => $this->option('bus'), 'type' => $this->option('type'), 'state' => $this->option('state'), 'all' => $this->option('all')]);
        if ($result === null) {
            return self::FAILURE;
        }

        if ($result['items'] === []) {
            $this->line('Nothing open.');

            return self::SUCCESS;
        }

        $this->table(['Id', 'Type', 'State', 'Project', 'From → to', 'TLDR'], array_map(fn ($item) => [
            $item['id'], $item['type'], BusData::state($item), $item['project'] ?? '', $item['poster'].' → '.($item['addressed_to'] ?? 'anyone'), $item['tldr'],
        ], $result['items']));

        return self::SUCCESS;
    }
}
