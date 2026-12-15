<?php

declare(strict_types=1);

namespace App\Remote;

use InvalidArgumentException;

/**
 * A connect line: a remote's settings for a bus in one line to copy and paste, such as the relay shows next to a new
 * token or on a bus page. `aibus-remote:<driver>:<payload>`, the payload being base64url (no padding) of a JSON
 * object of string settings. Every setting in it is optional: a line fills in what it has and leaves the rest. It can
 * hold a token, so it is a secret: never log or print it.
 */
final readonly class ConnectLine
{
    public const PREFIX = 'aibus-remote:';

    /**
     * @param  array<string, string>  $settings
     */
    private function __construct(public string $driver, public array $settings) {}

    /**
     * @throws InvalidArgumentException with a sentence for people when it is not a connect line
     */
    public static function parse(string $line): self
    {
        // A terminal may wrap a long line when it is copied: whitespace is never part of it.
        $line = (string) preg_replace('/\s+/', '', $line);
        if (! str_starts_with($line, self::PREFIX)) {
            throw new InvalidArgumentException('That is not a connect line: it starts with '.self::PREFIX.'.');
        }

        $parts = explode(':', substr($line, strlen(self::PREFIX)), 2);
        if (count($parts) !== 2 || preg_match('/^[a-z][a-z0-9_-]*$/', $parts[0]) !== 1) {
            throw new InvalidArgumentException('That connect line is not complete: copy the whole line again.');
        }
        [$driver, $payload] = $parts;

        $json = preg_match('/^[A-Za-z0-9_-]+$/', $payload) === 1 ? base64_decode(strtr($payload, '-_', '+/'), true) : false;
        $settings = $json === false ? null : json_decode($json, true);
        if (! is_array($settings) || array_is_list($settings) && $settings !== []) {
            throw new InvalidArgumentException('That connect line is not complete: copy the whole line again.');
        }
        foreach ($settings as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new InvalidArgumentException('That connect line is not complete: copy the whole line again.');
            }
        }
        $settings = array_filter(array_map('trim', $settings), fn (string $value) => $value !== '');
        if ($settings === []) {
            throw new InvalidArgumentException('That connect line has no settings in it.');
        }

        return new self($driver, $settings);
    }

    /**
     * The settings for a driver, checked against what it knows.
     *
     * @param  list<array{key: string}>  $fields  the driver's settings, as remote.drivers gives them
     * @return array<string, string>
     *
     * @throws InvalidArgumentException when the line is for another driver or has a setting the driver does not know
     */
    public function settingsFor(string $driver, array $fields): array
    {
        if ($this->driver !== $driver) {
            throw new InvalidArgumentException("That connect line is for a {$this->driver} remote, not {$driver}.");
        }
        $unknown = array_diff(array_keys($this->settings), array_column($fields, 'key'));
        if ($unknown !== []) {
            throw new InvalidArgumentException("That connect line has a setting {$driver} does not know: ".implode(', ', $unknown).'.');
        }

        return $this->settings;
    }

    /**
     * @param  array<string, string>  $settings
     */
    public static function make(string $driver, array $settings): string
    {
        return self::PREFIX.$driver.':'.rtrim(strtr(base64_encode((string) json_encode($settings, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }
}
