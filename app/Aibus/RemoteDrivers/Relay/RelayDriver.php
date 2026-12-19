<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers\Relay;

use App\Aibus\Remote\Remote;
use App\Aibus\RemoteDrivers\DriverSetting;
use App\Aibus\RemoteDrivers\RemoteDriver;
use React\Http\Browser;
use React\Socket\Connector;

/**
 * The aibus relay (`ai-bus-mcp-relay-server`, API v1): a server of our own that orders the events of each of its
 * buses. One aibus bus is one bus on the relay.
 */
final class RelayDriver implements RemoteDriver
{
    public const float TIMEOUT = 10.0;

    private const string NAME = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    public function description(): string
    {
        return 'The aibus relay: a server of our own, with a token per person (made on its tokens page).';
    }

    public function settings(): array
    {
        return [
            new DriverSetting('url', 'where the relay is, such as https://relay.example.com', label: 'URL'),
            new DriverSetting('token', 'your token, made on the relay\'s tokens page', secret: true, label: 'Token'),
            new DriverSetting('bus', 'the bus on the relay; the same name as this bus when left out', required: false, label: 'Bus on the relay'),
            new DriverSetting('ca_file', 'a CA file to trust, for a relay with a local certificate (Herd: ~/Library/Application Support/Herd/config/valet/CA/LaravelValetCASelfSigned.pem)', required: false, label: 'CA file'),
        ];
    }

    public function problems(array $settings, string $bus): array
    {
        $problems = [];
        if (preg_match('#^https?://[^\s/]+#', $settings['url'] ?? '') !== 1) {
            $problems[] = "'".($settings['url'] ?? '')."' is not a URL, such as https://relay.example.com.";
        }
        if (preg_match(self::NAME, $settings['bus'] ?? $bus) !== 1) {
            $problems[] = "'".($settings['bus'] ?? $bus)."' is not a bus name on the relay: lowercase letters, digits and -, at most 40 characters.";
        }
        if (isset($settings['ca_file']) && ! is_file(self::path($settings['ca_file']))) {
            $problems[] = "There is no CA file at {$settings['ca_file']}.";
        }

        return $problems;
    }

    public function where(array $settings, string $bus): string
    {
        return rtrim($settings['url'] ?? '', '/').' · '.($settings['bus'] ?? $bus);
    }

    public function connect(array $settings, string $bus): Remote
    {
        $tls = isset($settings['ca_file']) ? ['cafile' => self::path($settings['ca_file'])] : [];
        $connector = new Connector(['dns' => new SystemResolver, 'tls' => $tls, 'timeout' => self::TIMEOUT]);
        $browser = (new Browser($connector))->withTimeout(self::TIMEOUT)->withRejectErrorResponse(false);

        return new RelayRemote($browser, rtrim($settings['url'] ?? '', '/'), $settings['token'] ?? '', $settings['bus'] ?? $bus);
    }

    /**
     * A path as typed, with a leading ~ for the home folder.
     */
    private static function path(string $path): string
    {
        $home = getenv('HOME');

        return is_string($home) && $home !== '' && ($path === '~' || str_starts_with($path, '~/'))
            ? rtrim($home, '/').substr($path, 1)
            : $path;
    }
}
