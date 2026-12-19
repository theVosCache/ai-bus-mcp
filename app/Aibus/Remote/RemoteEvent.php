<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

/**
 * One message on a remote. `order` decides the thread (the remote's order, the referee for claims); `ref` is the
 * remote's own id for it. aibus reads type, id and writer from the text.
 */
final readonly class RemoteEvent
{
    public function __construct(
        public int $order,
        public string $ref,
        public string $text,
        public ?string $createdAt = null,
    ) {}
}
