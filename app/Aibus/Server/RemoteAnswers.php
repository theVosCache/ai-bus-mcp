<?php

declare(strict_types=1);

namespace App\Aibus\Server;

use App\Aibus\Bus\BusException;
use App\Aibus\Remote\BusRemote;
use App\Aibus\Remote\RemoteIdentity;
use App\Aibus\Remote\RemoteSync;
use App\Aibus\RemoteDrivers\RemoteDrivers;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Service\Server\Connection;

/**
 * What the methods that add a bus or change its remote say about that remote: its settings as shown (secrets as
 * …last4), whose the credentials are, and what an agent tells its user when a bus waits for its credentials.
 */
final readonly class RemoteAnswers
{
    public function __construct(public RemoteDrivers $drivers, private RemoteSync $remoteSync) {}

    public function refuseWait(Connection $connection): void
    {
        if ($connection->kind === 'wait') {
            throw BusException::refused('Buses are not managed from aibus wait.');
        }
    }

    /**
     * The settings an agent gives for a bus's remote, on top of the stored ones: never a secret (a token goes from
     * the user to aibus only), and checked without the secrets the user still has to give.
     *
     * @param  array<string, string>  $stored
     * @param  array<string, mixed>  $given
     * @return array<string, string>
     */
    public function agentSettings(string $driver, array $stored, array $given, string $bus): array
    {
        $secrets = array_values(array_intersect(array_keys($given), $this->drivers->secretKeys($driver)));
        if ($secrets !== []) {
            throw BusException::refused('A secret setting ('.implode(', ', $secrets).') never goes through an agent. Leave it out: aibus answers with the command for your user to set it, asked without showing it.');
        }

        return $this->drivers->check($driver, [...$stored, ...$given], $bus, secretsLater: true);
    }

    /**
     * What an agent tells its user about a remote bus that waits for its credentials.
     *
     * @return array{waiting: true, command: string, note: string}
     */
    public function waitingAnswer(BusRemote $remote): array
    {
        $command = $this->drivers->credentialsCommand($remote);

        return [
            'waiting' => true,
            'command' => $command,
            'note' => "Bus '{$remote->bus}' is set up for {$remote->driver} but waits for its credentials, which never go through an agent. Ask your user to run: {$command} (it asks them without showing them), or to paste a connect line holding the token: pbpaste | aibus bus:remote {$remote->bus} --connect=-. Nothing is synced or posted on this bus until then.",
        ];
    }

    public function withHandle(BusRemote $remote, RemoteIdentity $identity): BusRemote
    {
        if ($identity->handle === '' || AgentId::tryParse("claude@{$identity->handle}") === null) {
            throw BusException::refused("The remote did not give a usable name for these credentials ('{$identity->handle}').");
        }

        return new BusRemote($remote->bus, $remote->driver, $remote->settings, $identity->handle);
    }

    /**
     * Whose the credentials are, and what does not match this aibus.
     *
     * @return array{name: string, handle: string, warnings: list<string>}
     */
    public function identity(RemoteIdentity $identity, BusRemote $remote): array
    {
        $person = (string) config('aibus.person');
        $warnings = [];
        if ($remote->handle !== '' && $remote->handle !== $identity->handle) {
            $warnings[] = "The credentials now belong to {$identity->handle}, but this bus was set up for {$remote->handle}. Set them again with aibus bus:remote {$remote->bus}.";
        }
        if ($identity->handle !== $person) {
            $warnings[] = "aibus's person is '{$person}' but the remote knows you as '{$identity->handle}': posts from the TUI and the CLI (user@{$person}) will be refused. Set AIBUS_PERSON={$identity->handle}, and let your AIs name themselves <ai>@{$identity->handle}.";
        }
        if ($identity->canUseBus === false) {
            $warnings[] = "These credentials may not use this bus on the remote ({$this->drivers->get($remote->driver)->where($remote->settings, $remote->bus)}).";
        }

        return ['name' => $identity->name, 'handle' => $identity->handle, 'warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    public function shown(BusRemote $remote): array
    {
        return [
            'bus' => $remote->bus,
            'driver' => $remote->driver,
            'where' => $this->drivers->get($remote->driver)->where($remote->settings, $remote->bus),
            'settings' => $this->drivers->shown($remote->driver, $remote->settings),
            'sync' => $this->remoteSync->state($remote->bus),
        ];
    }
}
