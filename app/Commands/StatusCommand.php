<?php

declare(strict_types=1);

namespace App\Commands;

use App\Client\ServerClient;
use App\Server\Server;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class StatusCommand extends Command
{
    protected $signature = 'status {--json : Print the status as JSON}';

    protected $description = 'Show whether the server runs, its buses and who watches what';

    public function handle(): int
    {
        try {
            $status = (new ServerClient(['client' => 'cli', 'name' => 'aibus status'], autostart: false))->call('status');
        } catch (RuntimeException) {
            if ($this->option('json')) {
                $this->line(json_encode(['running' => false, 'socket' => Server::socketPath()]));
            } else {
                $this->line('aibus serve is not running.');
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode(['running' => true, ...$status], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line("aibus serve {$status['version']} runs (pid {$status['pid']}, since {$status['started_at']}), {$status['clients']} clients.");
        $this->table(['Bus', 'Default', 'Kind', 'Watching'], array_map(fn ($bus) => [
            $bus['name'], $bus['default'] ? 'yes' : '', $bus['kind'], implode(', ', $bus['watching']),
        ], $status['buses']));

        return self::SUCCESS;
    }
}
