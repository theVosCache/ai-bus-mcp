<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers;

use App\Aibus\Remote\Remote;

/**
 * A kind of remote: what settings a bus on it needs, and how to talk to it. Drivers are listed in config
 * `aibus.remote_drivers` (name => class); adding a remote kind means adding a driver, nothing else.
 */
interface RemoteDriver
{
    /**
     * One line for people: what this driver connects to.
     */
    public function description(): string;

    /**
     * @return list<DriverSetting>
     */
    public function settings(): array;

    /**
     * What is wrong with these settings (beyond missing required ones), as plain sentences.
     *
     * @param  array<string, string>  $settings
     * @return list<string>
     */
    public function problems(array $settings, string $bus): array;

    /**
     * Where the bus lives, for lists: never a secret.
     *
     * @param  array<string, string>  $settings
     */
    public function where(array $settings, string $bus): string;

    /**
     * @param  array<string, string>  $settings
     */
    public function connect(array $settings, string $bus): Remote;
}
