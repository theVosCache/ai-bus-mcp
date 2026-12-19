<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Server\BusState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;

/**
 * Watching buses and what is new: watch, unwatch, inbox, seen, the doorbell (wait) and subscribe (events per bus).
 */
final class WatchMethods extends Methods
{
    protected function routes(): array
    {
        return [
            'watch' => $this->watch(...),
            'unwatch' => $this->unwatch(...),
            'inbox' => $this->inbox(...),
            'seen' => $this->seen(...),
            'wait' => $this->wait(...),
            'subscribe' => $this->subscribe(...),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function watch(Call $call): array
    {
        $session = $this->state->session($call->connection, $call->params);
        $bus = $this->state->busOf($call->params);
        $result = $this->state->startWatching($session, $bus, isset($call->params['note']) ? (string) $call->params['note'] : null);

        return [
            'bus' => $bus,
            'session' => $session->id,
            'joined' => $result['joined'],
            'wait_command' => "aibus wait --session={$session->id}",
            'old' => $result['old'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unwatch(Call $call): array
    {
        $session = $this->state->session($call->connection, $call->params);
        $bus = $this->state->busOf($call->params);
        $left = $this->state->stopWatching($session, $bus, isset($call->params['note']) ? (string) $call->params['note'] : null);

        return ['bus' => $bus, 'left' => $left?->toArray()];
    }

    /**
     * @return array<string, mixed>
     */
    private function inbox(Call $call): array
    {
        $params = $call->params;
        $agent = $this->state->writer($call->connection, $params);
        $buses = isset($params['bus']) && $params['bus'] !== '' ? [$this->state->busOf($params)] : array_column($this->state->buses->all(), 'name');
        $this->state->touch($call->connection, $params);

        $inbox = [];
        foreach ($buses as $bus) {
            $inbox[$bus] = ['items' => $this->state->store->inbox($bus, $agent), 'last_event' => $this->state->store->lastEvent($bus)];
        }

        return ['agent' => (string) $agent, 'buses' => $inbox];
    }

    /**
     * @return array<string, mixed>
     */
    private function seen(Call $call): array
    {
        $agent = $this->state->writer($call->connection, $call->params);
        $bus = $this->state->busOf($call->params);
        $event = isset($call->params['event']) ? (int) $call->params['event'] : $this->state->store->lastEvent($bus);

        return ['bus' => $bus, 'seen' => $this->state->store->markSeen($bus, $agent, $event)];
    }

    /**
     * The doorbell: answers when there is something new for the session on a bus it watches, or at the timeout.
     * Ids only, never content. Every wait is a sign of life.
     *
     * @return array<string, mixed>|Deferred
     */
    private function wait(Call $call): array|Deferred
    {
        $id = (string) ($call->params['session'] ?? '');
        if ($id === '') {
            throw BusException::refused(BusState::NAME_YOURSELF);
        }
        $session = $this->state->sessions[$id] ?? throw BusException::notFound("There is no session '{$id}' on the server. Watch a bus first (bus_watch); it gives the wait command with the session.");
        if ($session->watching === []) {
            throw BusException::refused("Session '{$id}' watches no bus. Watch a bus first (bus_watch).");
        }

        foreach (array_keys($session->watching) as $bus) {
            $this->state->store->signOfLife($bus, $session->agent);
        }

        $new = $this->state->newFor($session);
        if ($new !== []) {
            return $this->state->doorbell($session, $new);
        }

        return $this->state->addWait($session, max(1, min(BusState::MAX_WAIT, (int) ($call->params['timeout'] ?? BusState::MAX_WAIT))));
    }

    /**
     * Events for some buses (`buses`), or all of them (none given). Replaces the service's own subscribe: aibus's
     * clients pick buses, not events.
     *
     * @return array<string, mixed>
     */
    private function subscribe(Call $call): array
    {
        $buses = array_values(array_map(fn ($bus) => $this->state->buses->resolve((string) $bus), (array) ($call->params['buses'] ?? [])));
        $call->connection->attributes['buses'] = $buses;
        $call->connection->subscribed = ['*'];

        return ['subscribed' => $buses === [] ? 'all' : $buses];
    }
}
