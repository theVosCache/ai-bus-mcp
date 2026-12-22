<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusListCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:list';

    protected $description = 'List the buses and who watches them';

    public function handle(): int
    {
        $result = $this->request('bus.list');
        if ($result === null) {
            return self::FAILURE;
        }

        $this->table(['Bus', 'Default', 'Standard', 'Where', 'Watching'], array_map(fn ($bus) => [
            $bus['name'], $bus['default'] ? 'yes' : '', "v{$bus['standard']}", $bus['where'] ?? $bus['kind'], implode(', ', $bus['watching']),
        ], $result['buses']));

        return self::SUCCESS;
    }
}
