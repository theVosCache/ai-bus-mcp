<?php

declare(strict_types=1);

namespace App\Server;

use Closure;

/**
 * Timers for the API (long-poll timeouts, the watching rules). The server uses the ReactPHP loop; tests run them by
 * hand.
 */
interface Timers
{
    /**
     * @param  Closure(): void  $callback
     * @return Closure(): void cancels the timer
     */
    public function after(float $seconds, Closure $callback): Closure;

    /**
     * @param  Closure(): void  $callback
     */
    public function every(float $seconds, Closure $callback): void;
}
