<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Tui\AibusScreen;
use App\Aibus\Tui\ServerBackend;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use TheVosCache\McpSuite\Tui\TerminalRunner;
use TheVosCache\McpSuite\Tui\TimingLog;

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
            $backend = new ServerBackend;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        TimingLog::defaults('AIBUS', (string) config('aibus.home'));
        AibusScreen::viewer($backend, TimingLog::fromEnvironment())->run(new TerminalRunner);

        return self::SUCCESS;
    }
}
