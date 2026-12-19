<?php

declare(strict_types=1);

namespace App\Console;

use LaravelZero\Framework\Kernel as BaseKernel;

/**
 * Runs aibus commands, but only after `aibus setup` succeeded once (AIBUS_SETUP_EXECUTED=true in the .env it writes).
 * Before that only setup itself and the commands that change nothing run: help, the list, the version, the MCP
 * process (its tools answer that aibus is not set up; nothing may be printed on its stdout) and the builder.
 */
final class Kernel extends BaseKernel
{
    public const string NOT_SET_UP = 'aibus is not set up yet. Run `aibus setup` first.';

    /** Commands that run before setup. */
    private const array ALLOWED = ['setup', 'list', 'help', 'completion', '_complete', 'mcp:start', 'mcp:inspector', 'app:build', 'skill:show', 'skill:standard', 'service:uninstall', 'self-update'];

    public function handle($input, $output = null)
    {
        $this->bootstrap();

        $command = $input->getFirstArgument();
        if (! self::isSetUp() && $command !== null && ! in_array($command, self::ALLOWED, true) && ! str_starts_with($command, 'make:')) {
            fwrite(STDERR, self::NOT_SET_UP.PHP_EOL);

            return 1;
        }

        return parent::handle($input, $output);
    }

    public static function isSetUp(): bool
    {
        return filter_var(config('aibus.setup_executed'), FILTER_VALIDATE_BOOLEAN);
    }
}
