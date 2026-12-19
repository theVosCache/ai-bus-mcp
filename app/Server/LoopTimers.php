<?php

declare(strict_types=1);

namespace App\Server;

use Closure;
use React\EventLoop\LoopInterface;

final readonly class LoopTimers implements Timers
{
    public function __construct(private LoopInterface $loop) {}

    public function after(float $seconds, Closure $callback): Closure
    {
        $timer = $this->loop->addTimer($seconds, $callback);

        return fn () => $this->loop->cancelTimer($timer);
    }

    public function every(float $seconds, Closure $callback): void
    {
        $this->loop->addPeriodicTimer($seconds, $callback);
    }
}
