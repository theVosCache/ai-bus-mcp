<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

final readonly class RemotePage
{
    /**
     * @param  list<RemoteEvent>  $events  oldest first
     * @param  string  $cursor  where the next pull starts; opaque to aibus
     * @param  bool  $more  whether there is more to read right away
     * @param  ?int  $standard  the version of the message standard the bus is on there; null when the remote does not say
     */
    public function __construct(
        public array $events,
        public string $cursor,
        public bool $more = false,
        public ?int $standard = null,
    ) {}
}
