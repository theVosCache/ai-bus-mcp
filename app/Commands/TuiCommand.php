<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Tui\BusScreen;
use App\Aibus\Tui\ServerBackend;
use App\Aibus\Tui\TerminalRunner;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class TuiCommand extends Command
{
    protected $signature = 'tui';

    protected $description = 'Manage the buses and watch them: open items, agents, history';

    public function handle(): int
    {
        if (! TerminalRunner::isInteractive()) {
            $this->error('aibus tui needs a terminal.');

            return self::FAILURE;
        }

        try {
            $screen = new BusScreen(new ServerBackend);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        (new TerminalRunner)->run(
            fn () => $screen->build(),
            fn (object $event) => $screen->handle($event),
            fn () => $screen->tick(),
        );

        return self::SUCCESS;
    }
}
