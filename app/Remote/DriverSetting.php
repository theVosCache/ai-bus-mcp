<?php

declare(strict_types=1);

namespace App\Remote;

/**
 * One setting a driver needs for a bus. A secret one is asked without showing it and only ever shown as `…last4`.
 */
final readonly class DriverSetting
{
    public function __construct(
        public string $key,
        public string $description,
        public bool $required = true,
        public bool $secret = false,
    ) {}

    /**
     * @return array{key: string, description: string, required: bool, secret: bool}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'description' => $this->description, 'required' => $this->required, 'secret' => $this->secret];
    }
}
