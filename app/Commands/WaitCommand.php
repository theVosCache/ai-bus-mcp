<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Bus\BusException;
use App\Aibus\Client\BusClient;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class WaitCommand extends Command
{
    protected $signature = 'wait {--session= : The session id (from bus_watch)} {--timeout=3600 : Seconds to wait at most}';

    protected $description = 'Wait until something new arrives for an AI session, print one line with the ids and exit (the doorbell)';

    public function handle(): int
    {
        $session = (string) $this->option('session');
        $timeout = max(1, min(3600, (int) $this->option('timeout')));

        try {
            $result = (new BusClient(['client' => 'wait', 'name' => 'aibus wait']))
                ->call('wait', ['session' => $session, 'timeout' => $timeout], $timeout + 30);
        } catch (BusException|RuntimeException $exception) {
            $this->line('aibus: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (($result['ended'] ?? false) === true) {
            $this->line('aibus: the session ended; watch a bus again to get a new wait command.');

            return self::FAILURE;
        }

        $new = (array) ($result['new'] ?? []);
        if ($new === []) {
            $this->line('aibus: nothing new');

            return self::SUCCESS;
        }

        $ids = implode(', ', array_map(fn (array $item) => "{$item['bus']}/{$item['id']}", $new));
        $this->line('aibus: '.count($new)." new for {$result['agent']}: {$ids}");

        return self::SUCCESS;
    }
}
