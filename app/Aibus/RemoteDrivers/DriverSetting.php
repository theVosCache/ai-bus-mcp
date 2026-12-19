<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers;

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
        public string $label = '',
    ) {}

    /**
     * How the setting is named for people (the TUI's form); the key when the driver gives no label.
     */
    public function label(): string
    {
        return $this->label !== '' ? $this->label : ucfirst(str_replace('_', ' ', $this->key));
    }

    /**
     * @return array{key: string, label: string, description: string, required: bool, secret: bool}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label(), 'description' => $this->description, 'required' => $this->required, 'secret' => $this->secret];
    }
}
