<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

/**
 * The remote of one bus: its driver, the driver's settings (secrets included: never shown or logged as they are) and
 * the handle the remote gave for those credentials.
 */
final readonly class BusRemote
{
    /**
     * @param  array<string, string>  $settings
     */
    public function __construct(
        public string $bus,
        public string $driver,
        public array $settings,
        public string $handle,
    ) {}

    /**
     * Set up (by an agent) but without its secret settings yet: nothing is synced or posted until the user gives
     * them. The remote gives the handle only once it has the credentials.
     */
    public function waiting(): bool
    {
        return $this->handle === '';
    }
}
