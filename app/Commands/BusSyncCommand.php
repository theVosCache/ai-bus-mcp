<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusSyncCommand extends Command
{
    use TalksToServer;

    protected $signature = 'bus:sync {--bus= : Only this bus}';

    protected $description = 'Sync the buses on a remote now: send what waits and read what is new';

    public function handle(): int
    {
        $result = $this->request('bus.sync', ['bus' => $this->option('bus')]);
        if ($result === null) {
            return self::FAILURE;
        }
        if ($result['remotes'] === []) {
            $this->line('No bus is on a remote; there is nothing to sync.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($result['remotes'] as $state) {
            if ($this->option('bus') !== null && $state['bus'] !== $this->option('bus')) {
                continue;
            }
            $line = self::describe($state);
            $state['error'] !== null ? $this->warn($line) : $this->line($line);
            $failed = $failed || $state['error'] !== null;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function describe(array $state): string
    {
        $synced = $state['synced_at'] !== null ? 'synced '.date('Y-m-d H:i:s', (int) strtotime((string) $state['synced_at'])) : 'not synced yet';
        $line = "{$state['bus']} ({$state['remote']}: {$state['where']}): {$synced}, {$state['pending']} waiting to be sent";

        return $state['error'] !== null ? "{$line}. {$state['error']}" : "{$line}.";
    }
}
