<?php

declare(strict_types=1);

namespace App\Server;

use Closure;

/**
 * Timers that only run when asked: for the API without a loop (tests, in-process use).
 */
final class ManualTimers implements Timers
{
    /** @var array<int, Closure(): void> */
    public array $pending = [];

    /** @var list<Closure(): void> */
    public array $periodic = [];

    private int $next = 0;

    public function after(float $seconds, Closure $callback): Closure
    {
        $id = $this->next++;
        $this->pending[$id] = $callback;

        return function () use ($id) {
            unset($this->pending[$id]);
        };
    }

    public function every(float $seconds, Closure $callback): void
    {
        $this->periodic[] = $callback;
    }

    /**
     * Runs every one-off timer now (as if their time has come).
     */
    public function fire(): void
    {
        foreach ($this->pending as $id => $callback) {
            unset($this->pending[$id]);
            $callback();
        }
    }

    /**
     * Runs every periodic timer once.
     */
    public function tick(): void
    {
        foreach ($this->periodic as $callback) {
            $callback();
        }
    }
}
