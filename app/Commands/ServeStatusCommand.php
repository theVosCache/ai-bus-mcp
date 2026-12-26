<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Client\BusClient;
use App\Aibus\Server\AibusService;
use Illuminate\Support\Facades\Date;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use TheVosCache\McpSuite\Common\Time\LocalTime;

class ServeStatusCommand extends Command
{
    protected $signature = 'serve:status {--json : Print the status as JSON}';

    protected $description = 'Show whether the server runs, its buses and who watches what';

    public function handle(): int
    {
        try {
            $status = (new BusClient(['client' => 'cli', 'name' => 'aibus serve:status'], autostart: false))->call('status');
        } catch (RuntimeException) {
            if ($this->option('json')) {
                $this->line((string) json_encode(['running' => false, 'socket' => AibusService::socketFile()]));
            } else {
                $this->line('The aibus server is not running.');
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['running' => true, ...$status], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line("The aibus server {$status['version']} runs (pid {$status['pid']}, since ".LocalTime::format(Date::parse($status['started_at']), 'Y-m-d H:i')."), {$status['clients']} clients.");
        $lastRun = isset($status['prune']['last_run']) ? LocalTime::format(Date::parse($status['prune']['last_run']), 'Y-m-d H:i') : 'not yet';
        $this->line("Closed items older than {$status['prune']['days']} days are removed every day; last run {$lastRun}.");
        $this->table(['Bus', 'Default', 'Where', 'Watching'], array_map(fn ($bus) => [
            $bus['name'], $bus['default'] ? 'yes' : '', $bus['where'] ?? $bus['kind'], implode(', ', $bus['watching']),
        ], $status['buses']));
        foreach ($status['remotes'] ?? [] as $state) {
            $line = BusSyncCommand::describe($state);
            $state['error'] !== null ? $this->warn($line) : $this->line($line);
        }

        return self::SUCCESS;
    }
}
