<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

final readonly class RemoteIdentity
{
    /**
     * @param  string  $handle  the <user> of every writer on the bus
     * @param  ?bool  $canUseBus  whether the credentials may use the bus's place on the remote (null: unknown)
     */
    public function __construct(
        public string $name,
        public string $handle,
        public ?bool $canUseBus = null,
    ) {}
}
