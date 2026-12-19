<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools\Concerns;

use App\Aibus\Remote\ConnectLine;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;

/**
 * The remote part of bus_add and bus_remote: a driver, its settings and a connect line without a secret (such as
 * the relay's bus line). Secrets are refused by the server: the user gives them with the command it answers.
 */
trait RemoteSettingsInput
{
    /**
     * @return array{remote: ?string, settings: array<string, string>}
     *
     * @throws InvalidArgumentException when the connect line is not one
     */
    protected function remoteInput(Request $request): array
    {
        $driver = $request->get('remote') ?: null;
        $settings = [];
        foreach ((array) ($request->get('settings') ?? []) as $key => $value) {
            $settings[(string) $key] = (string) $value;
        }

        $line = trim((string) ($request->get('connect') ?? ''));
        if ($line !== '') {
            $parsed = ConnectLine::parse($line);
            if ($driver !== null && $driver !== $parsed->driver) {
                throw new InvalidArgumentException("That connect line is for a {$parsed->driver} remote, not {$driver}.");
            }
            $driver = $parsed->driver;
            $settings = [...$parsed->settings, ...$settings];
        }

        return ['remote' => $driver, 'settings' => $settings];
    }

    /**
     * @return array<string, mixed>
     */
    protected function remoteSchema(JsonSchema $schema): array
    {
        return [
            'remote' => $schema->string()->description('The remote driver, such as relay (bus_buses shows the buses; aibus bus:drivers the drivers).'),
            'settings' => $schema->object()->description('The driver\'s settings that are not secret, such as {"url": "https://relay.example.com", "bus": "team"}. Never a token: aibus refuses it and answers with the command for your user to set it.'),
            'connect' => $schema->string()->description('A connect line without a token, such as the line on a bus page of the relay (aibus-remote:relay:…): it fills in the driver and those settings.'),
        ];
    }
}
