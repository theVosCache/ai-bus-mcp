<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers;

use App\Aibus\Bus\BusException;
use App\Aibus\Remote\BusRemote;
use Illuminate\Contracts\Container\Container;

/**
 * The remote drivers aibus knows (config `aibus.remote_drivers`, name => class).
 */
final readonly class RemoteDrivers
{
    public function __construct(private Container $container) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys((array) config('aibus.remote_drivers'));
    }

    public function get(string $name): RemoteDriver
    {
        $class = config("aibus.remote_drivers.{$name}");
        if (! is_string($class)) {
            throw BusException::invalid("'{$name}' is not a remote driver. Drivers: ".(implode(', ', $this->names()) ?: 'none').'.');
        }

        $driver = $this->container->make($class);
        if (! $driver instanceof RemoteDriver) {
            throw BusException::invalid("The remote driver '{$name}' ({$class}) does not implement ".RemoteDriver::class.'.');
        }

        return $driver;
    }

    /**
     * Checks settings against a driver: unknown keys, missing required ones and the driver's own problems. Empty
     * values are left out.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, string> the settings to store
     */
    public function check(string $driver, array $settings, string $bus, bool $secretsLater = false): array
    {
        $known = [];
        foreach ($this->get($driver)->settings() as $setting) {
            $known[$setting->key] = $setting;
        }

        $clean = [];
        $problems = [];
        foreach ($settings as $key => $value) {
            if (! isset($known[$key])) {
                $problems[] = "'{$key}' is not a setting of the {$driver} driver. Settings: ".implode(', ', array_keys($known)).'.';

                continue;
            }
            if ($value !== null && trim((string) $value) !== '') {
                $clean[$key] = trim((string) $value);
            }
        }
        foreach ($known as $key => $setting) {
            if ($setting->required && ! isset($clean[$key]) && ! ($secretsLater && $setting->secret)) {
                $problems[] = "The {$driver} driver needs '{$key}': {$setting->description}";
            }
        }
        if ($problems === []) {
            $problems = $this->get($driver)->problems($clean, $bus);
        }
        if ($problems !== []) {
            throw new BusException('invalid', 'The remote settings are not right: '.implode(' ', $problems), $problems);
        }

        return $clean;
    }

    /**
     * The secret settings of a driver (a token): what never goes through an agent.
     *
     * @return list<string>
     */
    public function secretKeys(string $driver): array
    {
        return array_values(array_map(fn ($setting) => $setting->key, array_filter($this->get($driver)->settings(), fn ($setting) => $setting->secret)));
    }

    /**
     * The required secret settings these settings do not have yet.
     *
     * @param  array<string, string>  $settings
     * @return list<string>
     */
    public function missingSecrets(string $driver, array $settings): array
    {
        return array_values(array_map(fn ($setting) => $setting->key, array_filter(
            $this->get($driver)->settings(),
            fn ($setting) => $setting->secret && $setting->required && ($settings[$setting->key] ?? '') === '',
        )));
    }

    /**
     * The command the user runs to give a bus's remote its secret settings: asked without showing them.
     */
    public function credentialsCommand(BusRemote $remote): string
    {
        $keys = $this->missingSecrets($remote->driver, $remote->settings) ?: $this->secretKeys($remote->driver);

        return "aibus bus:remote {$remote->bus} ".implode(' ', array_map(fn ($key) => "--change={$key}", $keys));
    }

    /**
     * Settings as they may be shown: secrets as their last four characters.
     *
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    public function shown(string $driver, array $settings): array
    {
        $secret = [];
        foreach ($this->get($driver)->settings() as $setting) {
            $secret[$setting->key] = $setting->secret;
        }

        $shown = [];
        foreach ($settings as $key => $value) {
            $shown[$key] = ($secret[$key] ?? true) ? self::mask($value) : $value;
        }

        return $shown;
    }

    /**
     * @return list<array{name: string, description: string, settings: list<array<string, mixed>>}>
     */
    public function describe(): array
    {
        return array_map(fn (string $name) => [
            'name' => $name,
            'description' => $this->get($name)->description(),
            'settings' => array_map(fn (DriverSetting $setting) => $setting->toArray(), $this->get($name)->settings()),
        ], $this->names());
    }

    public static function mask(string $value): string
    {
        return '…'.substr($value, -4);
    }
}
