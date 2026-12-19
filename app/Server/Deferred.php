<?php

declare(strict_types=1);

namespace App\Server;

use App\Aibus\Bus\BusException;
use Closure;

/**
 * An answer that comes later (a long-poll, a call to a remote). The server keeps the request open; `resolve` sends the
 * answer, `reject` an error.
 */
final class Deferred
{
    private ?Closure $send = null;

    private ?Closure $fail = null;

    private bool $done = false;

    /** @var list<Closure(): void> */
    private array $onCancel = [];

    /**
     * @param  Closure(array<string, mixed>): void  $send
     * @param  ?Closure(BusException): void  $fail
     */
    public function bind(Closure $send, ?Closure $fail = null): void
    {
        $this->send = $send;
        $this->fail = $fail;
    }

    public function reject(BusException $error): void
    {
        if ($this->done || $this->fail === null) {
            return;
        }
        $this->done = true;
        ($this->fail)($error);
        $this->cancel();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function resolve(array $result): void
    {
        if ($this->done || $this->send === null) {
            return;
        }
        $this->done = true;
        ($this->send)($result);
        $this->cancel();
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    /**
     * @param  Closure(): void  $callback  run when it is resolved or the connection closes (stop timers)
     */
    public function onCancel(Closure $callback): void
    {
        $this->onCancel[] = $callback;
    }

    public function cancel(): void
    {
        $this->done = true;
        foreach ($this->onCancel as $callback) {
            $callback();
        }
        $this->onCancel = [];
    }
}
