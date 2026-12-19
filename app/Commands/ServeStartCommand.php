<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Bus\Storage\Database;
use App\Aibus\Skill\StandardCopy;
use App\Server\Server;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class ServeStartCommand extends Command
{
    protected $signature = 'serve:start';

    protected $description = 'Run the aibus server: the one owner of the bus data, for every client on this laptop';

    public function handle(): int
    {
        Database::open();
        StandardCopy::sync();
        $server = resolve(Server::class);

        try {
            $server->start();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('The aibus server listens on '.Server::socketPath());
        $server->loop()->run();

        return self::SUCCESS;
    }
}
