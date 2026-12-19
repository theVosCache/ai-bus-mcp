<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Bus\BusException;
use App\Aibus\Client\BusClient;
use App\Aibus\Server\AibusService;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class ServeStopCommand extends Command
{
    protected $signature = 'serve:stop';

    protected $description = 'Stop the running aibus server';

    public function handle(): int
    {
        if (is_file(AibusService::launchAgentPlist())) {
            $this->error('The aibus server runs as a launchd service, which starts it again. Stop it with `aibus service:uninstall`.');

            return self::FAILURE;
        }

        $client = new BusClient(['client' => 'cli', 'name' => 'aibus serve:stop'], autostart: false);

        try {
            $client->call('server.stop');
        } catch (BusException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (RuntimeException) {
            $this->line('The aibus server is not running.');

            return self::SUCCESS;
        }
        $client->close();

        $until = microtime(true) + 5;
        while (file_exists(AibusService::socketFile()) && microtime(true) < $until) {
            Sleep::usleep(50_000);
        }

        if (file_exists(AibusService::socketFile())) {
            $this->error('The aibus server did not stop within 5 seconds.');

            return self::FAILURE;
        }

        $this->info('The aibus server stopped.');

        return self::SUCCESS;
    }
}
