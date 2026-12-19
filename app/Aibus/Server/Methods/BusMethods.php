<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Remote\BusRemote;
use App\Aibus\Remote\RemoteIdentity;
use App\Aibus\Server\BusState;
use App\Aibus\Server\RemoteAnswers;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;

/**
 * The buses: bus.list, bus.add (local, or on a remote), bus.remove and bus.default. Buses are the user's to manage;
 * an agent may add one, never with a secret.
 */
final class BusMethods extends Methods
{
    public function __construct(BusState $state, private readonly RemoteAnswers $remotes)
    {
        parent::__construct($state);
    }

    protected function routes(): array
    {
        return [
            'bus.list' => fn (Call $call): array => ['buses' => $this->state->busList()],
            'bus.add' => $this->add(...),
            'bus.remove' => fn (Call $call): array => $this->state->manageBuses($call->connection, fn () => $this->state->buses->remove((string) ($call->params['name'] ?? ''))),
            'bus.default' => fn (Call $call): array => $this->state->manageBuses($call->connection, fn () => $this->state->buses->setDefault((string) ($call->params['name'] ?? ''))),
        ];
    }

    /**
     * Adds a bus. With `remote` (a driver) and its `settings` the bus lives on that remote: the remote is asked first
     * whose credentials these are, and that handle is the <user> every writer on the bus must have. An agent may add
     * a bus too, but never gives a secret setting: its remote bus waits for the user to give those (`waiting`).
     *
     * @return array<string, mixed>|Deferred
     */
    private function add(Call $call): array|Deferred
    {
        $this->remotes->refuseWait($call->connection);
        $params = $call->params;
        $name = (string) ($params['name'] ?? '');
        $driver = isset($params['remote']) && $params['remote'] !== '' ? (string) $params['remote'] : null;
        if ($driver === null) {
            return $this->state->manageBuses(null, fn () => $this->state->buses->add($name));
        }

        $this->state->buses->checkNew($name);
        if (BusState::isAi($call->connection)) {
            $settings = $this->remotes->agentSettings($driver, [], (array) ($params['settings'] ?? []), $name);
            if ($this->remotes->drivers->missingSecrets($driver, $settings) !== []) {
                $remote = new BusRemote($name, $driver, $settings, '');
                $this->state->manageBuses(null, fn () => $this->state->buses->add($name, $remote));

                return ['buses' => $this->state->busList(), 'remote' => $this->remotes->shown($remote), ...$this->remotes->waitingAnswer($remote)];
            }
        } else {
            $settings = $this->remotes->drivers->check($driver, (array) ($params['settings'] ?? []), $name);
        }

        $added = $this->state->remoteSync->identify($driver, $settings, $name)->then(function (RemoteIdentity $identity) use ($name, $driver, $settings) {
            $remote = $this->remotes->withHandle(new BusRemote($name, $driver, $settings, ''), $identity);
            $this->state->manageBuses(null, fn () => $this->state->buses->add($name, $remote));
            $this->state->remoteSync->sync($name);

            return ['buses' => $this->state->busList(), 'remote' => $this->remotes->shown($remote), ...$this->remotes->identity($identity, $remote)];
        });

        return $this->state->later($added, BusState::REMOTE_CALL_SECONDS, fn () => throw BusException::unavailable('The remote did not answer in time. Nothing was added.'));
    }
}
