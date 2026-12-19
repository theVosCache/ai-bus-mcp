<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use Closure;
use Illuminate\Support\Sleep;
use PhpTui\Term\Actions;
use PhpTui\Term\ClearType;
use PhpTui\Term\InformationProvider\SizeFromSttyProvider;
use PhpTui\Term\Terminal;
use PhpTui\Term\TerminalInformation\Size;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend as Backend;
use PhpTui\Tui\Display\Display;
use PhpTui\Tui\DisplayBuilder;
use PhpTui\Tui\Widget\Widget;

/**
 * Runs a screen fullscreen in the terminal: draws it, passes keys on, ticks about every 10 ms, and puts the terminal
 * back however it ends. A trimmed copy of mdvrc-v2's runner (without its timing log).
 */
final class TerminalRunner
{
    private const float SIZE_CHECK_SECONDS = 0.25;

    private ?Terminal $terminal = null;

    private ?Display $display = null;

    private bool $needsRedraw = true;

    /** The terminal settings from before the screen started (`stty -g`), put back exactly at the end. */
    private ?string $savedSettings = null;

    public static function isInteractive(): bool
    {
        return function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /**
     * @param  Closure(): Widget  $render
     * @param  Closure(object): TickResult  $onEvent
     * @param  Closure(): TickResult  $onTick
     */
    public function run(Closure $render, Closure $onEvent, Closure $onTick): void
    {
        $saved = trim((string) shell_exec('stty -g 2>/dev/null'));
        $this->savedSettings = $saved !== '' ? $saved : null;

        $terminal = Terminal::new(infoProvider: SizeFromSttyProvider::new());
        $this->terminal = $terminal;
        $this->display = DisplayBuilder::default(Backend::new($terminal))->fullscreen()->build();
        $terminal->enableRawMode();
        $terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide());
        register_shutdown_function(fn () => $this->restore());

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGHUP, SIGINT] as $signal) {
                pcntl_signal($signal, function () use ($signal): void {
                    $this->restore();

                    exit(128 + $signal);
                });
            }
        }

        try {
            $lastSize = $terminal->info(Size::class);
            $lastCheck = microtime(true);

            while (true) {
                if (microtime(true) - $lastCheck >= self::SIZE_CHECK_SECONDS) {
                    $lastCheck = microtime(true);
                    $size = $terminal->info(Size::class);
                    if ($size != $lastSize) {
                        $lastSize = $size;
                        $terminal->execute(Actions::clear(ClearType::All));
                        $this->display = DisplayBuilder::default(Backend::new($terminal))->fullscreen()->build();
                        $this->needsRedraw = true;
                    }
                }

                $tick = $onTick();
                if ($tick === TickResult::Quit) {
                    return;
                }
                $this->needsRedraw = $this->needsRedraw || $tick === TickResult::Redraw;

                if ($this->needsRedraw) {
                    $this->display->draw($render());
                    $this->needsRedraw = false;
                }

                $event = $terminal->events()->next();
                if ($event === null) {
                    Sleep::usleep(10_000);

                    continue;
                }

                while ($event !== null) {
                    if ($onEvent($event) === TickResult::Quit) {
                        return;
                    }
                    $this->needsRedraw = true;
                    $event = $terminal->events()->next();
                }
            }
        } finally {
            $this->display?->clear();
            $this->restore();
        }
    }

    private function restore(): void
    {
        $terminal = $this->terminal;
        if ($terminal === null) {
            return;
        }

        $this->terminal = $this->display = null;
        $terminal->execute(Actions::cursorShow(), Actions::alternateScreenDisable(), Actions::reset());
        $terminal->disableRawMode();

        // php-term restores its own copy of the settings, which can differ (PENDIN); put back what was there.
        if ($this->savedSettings !== null) {
            exec('stty '.escapeshellarg($this->savedSettings).' 2>/dev/null');
        }
    }
}
