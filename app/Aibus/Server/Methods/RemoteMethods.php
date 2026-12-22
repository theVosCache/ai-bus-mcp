<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\MoveToVersion2;
use App\Aibus\Remote\BusRemote;
use App\Aibus\Remote\RemoteIdentity;
use App\Aibus\Server\BusState;
use App\Aibus\Server\RemoteAnswers;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;

/**
 * The remotes of buses: remote.drivers, bus.remote (show and check), bus.remote.set, bus.remote.remove and bus.sync.
 */
final class RemoteMethods extends Methods
{
    public function __construct(BusState $state, private readonly RemoteAnswers $remotes, private readonly MoveToVersion2 $mover)
    {
        parent::__construct($state);
    }

    protected function routes(): array
    {
        return [
            'remote.drivers' => fn (Call $call): array => ['drivers' => $this->remotes->drivers->describe()],
            'bus.remote' => $this->show(...),
            'bus.remote.set' => $this->set(...),
            'bus.remote.remove' => $this->remove(...),
            'bus.sync' => $this->sync(...),
        ];
    }

    /**
     * A remote bus's remote: the driver, where, the settings (secrets as …last4), the sync state, and a check of the
     * credentials.
     *
     * @return array<string, mixed>|Deferred
     */
    private function show(Call $call): array|Deferred
    {
        $this->state->requireUser($call->connection, 'Only the user looks at a bus\'s remote settings (aibus bus:remote).');
        $remote = $this->remoteOf($this->state->busOf($call->params));
        if ($remote->waiting()) {
            $waiting = $this->remotes->waitingAnswer($remote);

            return [...$this->remotes->shown($remote), 'name' => '', 'handle' => '', 'warnings' => [$waiting['note']], ...$waiting];
        }

        $checked = $this->state->remoteSync->identify($remote->driver, $remote->settings, $remote->bus)
            ->then(fn (RemoteIdentity $identity) => [...$this->remotes->shown($remote), ...$this->remotes->identity($identity, $remote)]);

        return $this->state->later($checked, BusState::REMOTE_CALL_SECONDS, fn () => throw BusException::unavailable('The remote did not answer in time.'));
    }

    /**
     * Changes settings of a bus's remote (a new token, another URL). An empty value removes an optional setting.
     * The new settings are checked with the remote before they are stored.
     *
     * @return array<string, mixed>|Deferred
     */
    private function set(Call $call): array|Deferred
    {
        $this->remotes->refuseWait($call->connection);
        $params = $call->params;
        $bus = $this->state->busOf($params);
        $remote = $this->state->buses->remoteOf($bus);
        if ($remote === null) {
            // A local bus gets a remote: only while it has no messages, which would stay on this laptop only.
            $driver = (string) ($params['remote'] ?? '');
            if ($driver === '') {
                throw BusException::invalid("'{$bus}' is a local bus: give the driver (remote) to put it on a remote.");
            }
            if ($this->state->buses->hasMessages($bus)) {
                throw BusException::refused("Bus '{$bus}' already has messages, which are only on this laptop. Add a new bus for the remote instead.");
            }
            $this->remotes->drivers->get($driver);
            $remote = new BusRemote($bus, $driver, [], '');
        } elseif (isset($params['remote']) && $params['remote'] !== '' && $params['remote'] !== $remote->driver) {
            throw BusException::refused("Bus '{$bus}' is on {$remote->driver}. Remove its remote first to use another driver.");
        }
        $isNew = $remote->handle === '';
        if (BusState::isAi($call->connection)) {
            $settings = $this->remotes->agentSettings($remote->driver, $remote->settings, (array) ($params['settings'] ?? []), $remote->bus);
            if ($this->remotes->drivers->missingSecrets($remote->driver, $settings) !== []) {
                $waiting = new BusRemote($remote->bus, $remote->driver, $settings, '');
                $this->state->buses->setRemote($remote->bus, $waiting);
                $this->state->emit('bus.changed', ['buses' => $this->state->busList()]);

                return [...$this->remotes->shown($waiting), ...$this->remotes->waitingAnswer($waiting)];
            }
        } else {
            $settings = $this->remotes->drivers->check($remote->driver, [...$remote->settings, ...(array) ($params['settings'] ?? [])], $remote->bus);
        }

        $changed = $this->state->remoteSync->identify($remote->driver, $settings, $remote->bus)->then(function (RemoteIdentity $identity) use ($remote, $settings, $isNew) {
            $updated = $this->remotes->withHandle(new BusRemote($remote->bus, $remote->driver, $settings, ''), $identity);
            $this->state->buses->setRemote($remote->bus, $updated);
            $this->state->emit('bus.changed', ['buses' => $this->state->busList()]);
            $this->state->remoteSync->sync($remote->bus);
            $warnings = ! $isNew && $remote->handle !== $updated->handle
                ? ["These credentials belong to {$updated->handle}, the old ones to {$remote->handle}: writers on this bus are now <ai>@{$updated->handle}."]
                : [];
            $identity = $this->remotes->identity($identity, $updated);

            return [...$this->remotes->shown($updated), ...$identity, 'warnings' => [...$warnings, ...$identity['warnings']]];
        });

        return $this->state->later($changed, BusState::REMOTE_CALL_SECONDS, fn () => throw BusException::unavailable('The remote did not answer in time. Nothing was changed.'));
    }

    /**
     * Makes a remote bus local again. Its messages stay; what was not sent yet stays on this laptop only.
     *
     * @return array<string, mixed>
     */
    private function remove(Call $call): array
    {
        $this->state->requireUser($call->connection, 'Buses are managed by the user (aibus bus:* or the TUI), not by an agent.');
        $remote = $this->remoteOf($this->state->busOf($call->params));

        return $this->state->manageBuses($call->connection, function () use ($remote): void {
            $this->state->buses->setRemote($remote->bus, null);
            // Nobody else reads a local bus: it is always on the newest version of the message standard.
            $this->mover->localBuses();
        });
    }

    /**
     * Syncs one remote bus, or all of them, now.
     *
     * @return array<string, mixed>|Deferred
     */
    private function sync(Call $call): array|Deferred
    {
        $states = fn () => ['remotes' => $this->state->remoteSync->states()];

        if (isset($call->params['bus']) && $call->params['bus'] !== '') {
            $bus = $this->state->busOf($call->params);
            if ($this->state->buses->remoteOf($bus) === null) {
                throw BusException::invalid("'{$bus}' is a local bus; there is nothing to sync.");
            }
            $done = $this->state->remoteSync->sync($bus, checkThreads: true);
        } else {
            $done = $this->state->remoteSync->syncAll(checkThreads: true);
        }

        return $this->state->later($done->then($states), BusState::REMOTE_CALL_SECONDS, $states);
    }

    private function remoteOf(string $bus): BusRemote
    {
        return $this->state->buses->remoteOf($bus) ?? throw BusException::invalid("'{$bus}' is a local bus; it has no remote.");
    }
}
