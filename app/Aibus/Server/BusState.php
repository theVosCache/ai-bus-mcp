<?php

declare(strict_types=1);

namespace App\Aibus\Server;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\Draft;
use App\Aibus\Bus\Posted;
use App\Aibus\Remote\RemoteError;
use App\Aibus\Remote\RemoteSync;
use Closure;
use Illuminate\Support\Str;
use React\Promise\PromiseInterface;
use RuntimeException;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Service\Server\Timers;
use Throwable;

/**
 * What the aibus service keeps in memory and every group of methods shares: the sessions, the long-polls waiting for
 * something new (the doorbell), who a connection is, and the events to the clients that subscribed. Everything else is
 * in the BusStore.
 */
final class BusState
{
    public const string NAME_YOURSELF = 'Tell aibus who you are first: call bus_session with agent set to your id, <ai>@<user> (for example claude@matthijs). It becomes this connection\'s session.';

    /** Watching ends after this long without a sign of life. */
    public const int QUIET_MINUTES = 120;

    /** Watching ends when a CHECK IN REQUEST stays unanswered this long. */
    public const int CHECK_IN_MINUTES = 15;

    /** The longest a wait may last. */
    public const int MAX_WAIT = 3600;

    /** How long a post on a remote bus waits for the remote's answer before it answers `queued`. */
    public const float REMOTE_POST_SECONDS = 5.0;

    /** How long a call to a remote (test, add, sync) may take before the answer says it did not finish. */
    public const float REMOTE_CALL_SECONDS = 12.0;

    /** @var array<string, Session> */
    public array $sessions = [];

    /** @var array<int, array{session: string, deferred: Deferred}> long-polls waiting for something new */
    public array $waits = [];

    /** When the closed items were last cleaned up. */
    public ?string $lastPrune = null;

    /** Set while a post is stored, so the post itself (not the listener) starts the sync it waits for. */
    public bool $posting = false;

    private int $nextWait = 0;

    private ?Service $service = null;

    public function __construct(
        public readonly BusStore $store,
        public readonly BusRegistry $buses,
        public readonly RemoteSync $remoteSync,
    ) {
        $this->store->onPosted(fn (Posted $posted) => $this->posted($posted));
        $this->remoteSync->onEvent(fn (string $event, array $data) => $this->remoteEvent($event, $data));
    }

    /**
     * The service this state belongs to (set when it starts): for its timers and events.
     */
    public function attach(Service $service): void
    {
        $this->service = $service;
    }

    public function timers(): Timers
    {
        return $this->service()->timers();
    }

    public function stopService(): void
    {
        $this->service()->stop();
    }

    /**
     * @return array<int, Connection>
     */
    public function connections(): array
    {
        return $this->service?->connections() ?? [];
    }

    // --- Who a connection is -------------------------------------------------------------------------------------

    public static function isAi(Connection $connection): bool
    {
        return $connection->kind === 'mcp';
    }

    /**
     * The AI an `mcp` connection named itself as (session.open with `ai`), or the person (user@<person>) for the other
     * kinds. Null for an AI that has not named itself yet.
     */
    public function agentOf(Connection $connection): ?AgentId
    {
        if (self::isAi($connection)) {
            $agent = $connection->attributes['agent'] ?? null;

            return $agent instanceof AgentId ? $agent : null;
        }

        return new AgentId(AgentId::PERSON, (string) config('aibus.person'));
    }

    public function defaultSessionOf(Connection $connection): ?string
    {
        $id = $connection->attributes['default_session'] ?? null;

        return is_string($id) ? $id : null;
    }

    public function requireAi(Connection $connection): void
    {
        if (! self::isAi($connection)) {
            throw BusException::refused('Only an AI (an MCP client) has sessions and watches buses.');
        }
    }

    public function requireUser(Connection $connection, string $why): void
    {
        if (self::isAi($connection) || $connection->kind === 'wait') {
            throw BusException::refused($why);
        }
    }

    /**
     * The session a request is for: the one named in `session`, or the connection's default session.
     *
     * @param  array<string, mixed>  $params
     */
    public function session(Connection $connection, array $params): Session
    {
        $this->requireAi($connection);
        $id = isset($params['session']) && $params['session'] !== '' ? (string) $params['session'] : $this->defaultSessionOf($connection);
        if ($id === null) {
            throw BusException::refused(self::NAME_YOURSELF);
        }
        $session = $this->sessions[$id] ?? null;

        if ($session === null || ($session->connection !== $connection->id && $connection->kind !== 'wait')) {
            throw BusException::notFound("There is no session '{$id}' on this connection.");
        }

        return $session;
    }

    /**
     * Who writes: the session's agent for an AI, the person for the other clients.
     *
     * @param  array<string, mixed>  $params
     */
    public function writer(Connection $connection, array $params): AgentId
    {
        return self::isAi($connection)
            ? $this->session($connection, $params)->agent
            : $this->agentOf($connection) ?? throw BusException::invalid('Send hello first.');
    }

    /**
     * A tool call is a sign of life for the 2-hour rule.
     *
     * @param  array<string, mixed>  $params
     */
    public function touch(Connection $connection, array $params): void
    {
        if (! self::isAi($connection)) {
            return;
        }
        $session = $this->session($connection, $params);
        foreach (array_keys($session->watching) as $bus) {
            $this->store->signOfLife($bus, $session->agent);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function busOf(array $params): string
    {
        return $this->buses->resolve(isset($params['bus']) ? (string) $params['bus'] : null);
    }

    /**
     * The buses, with who watches each and, for a remote bus, its sync state.
     *
     * @param  ?list<array<string, mixed>>  $watchers  what watchers() gave, when the caller has it already
     * @return list<array<string, mixed>>
     */
    public function busList(?array $watchers = null): array
    {
        $watchers ??= $this->watchers();
        $open = $this->store->openCounts();

        return array_map(fn (array $bus) => [
            ...$bus,
            'open' => $open[$bus['name']] ?? 0,
            'watching' => array_column(array_filter($watchers, fn ($w) => $w['bus'] === $bus['name']), 'agent'),
            ...($bus['remote'] !== null ? ['sync' => $this->remoteSync->state($bus['name'])] : []),
        ], $this->buses->all());
    }

    /**
     * A change to the buses, by the user only (a null connection: aibus itself); the clients that subscribed hear of
     * it.
     *
     * @return array<string, mixed>
     */
    public function manageBuses(?Connection $connection, callable $change): array
    {
        if ($connection instanceof Connection && self::isAi($connection)) {
            throw BusException::refused('Buses are managed by the user (aibus bus:* or the TUI), not by an agent.');
        }
        $change();
        $this->emit('bus.changed', ['buses' => $this->busList()]);

        return ['buses' => $this->busList()];
    }

    // --- Sessions -------------------------------------------------------------------------------------------------

    public function newSession(Connection $connection, AgentId $agent): Session
    {
        $session = new Session('s-'.Str::lower(Str::random(10)), $connection->id, $agent);
        $this->sessions[$session->id] = $session;
        $this->emit('session.opened', ['session' => $session->id, 'agent' => (string) $session->agent]);

        return $session;
    }

    public function closeSession(Session $session): void
    {
        foreach ($this->waits as $key => $wait) {
            if ($wait['session'] === $session->id) {
                unset($this->waits[$key]);
                $wait['deferred']->resolve(['agent' => (string) $session->agent, 'new' => [], 'ended' => true]);
            }
        }

        foreach (array_keys($session->watching) as $bus) {
            $this->stopWatching($session, $bus);
        }
        unset($this->sessions[$session->id]);
        $this->emit('session.closed', ['session' => $session->id, 'agent' => (string) $session->agent]);
    }

    /**
     * The connection closed (the client exited, or was killed): every session on it ends and leaves its buses.
     */
    public function disconnected(Connection $connection): void
    {
        foreach ($this->sessions as $session) {
            if ($session->connection === $connection->id) {
                $this->closeSession($session);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sessionList(): array
    {
        $names = [];
        foreach ($this->connections() as $connection) {
            $names[$connection->id] = $connection->name;
        }

        return array_values(array_map(fn (Session $session) => [
            'id' => $session->id,
            'agent' => (string) $session->agent,
            'watching' => array_keys($session->watching),
            'client' => $names[$session->connection] ?? null,
        ], $this->sessions));
    }

    // --- Watching -------------------------------------------------------------------------------------------------

    /**
     * @return array{joined: bool, old: list<array<string, mixed>>}
     */
    public function startWatching(Session $session, string $bus, ?string $note = null): array
    {
        $bus = $this->buses->resolve($bus);

        foreach ($this->sessions as $other) {
            if ($other !== $session && $other->agent->equals($session->agent) && isset($other->watching[$bus])) {
                throw BusException::refused("{$session->agent} already watches '{$bus}' from another session. Watch another bus from this session, or stop watching there first.");
            }
        }

        $result = $this->store->watch($bus, $session->agent, $note);
        $session->watching[$bus] ??= $this->store->lastEvent($bus);
        $this->emit('watch.started', ['bus' => $bus, 'agent' => (string) $session->agent, 'session' => $session->id]);

        return $result;
    }

    public function stopWatching(Session $session, string $bus, ?string $note = null): ?Posted
    {
        unset($session->watching[$bus]);
        foreach ($this->sessions as $other) {
            if ($other !== $session && $other->agent->equals($session->agent) && isset($other->watching[$bus])) {
                return null;
            }
        }

        $left = $this->store->unwatch($bus, $session->agent, $note);
        $this->emit('watch.ended', ['bus' => $bus, 'agent' => (string) $session->agent, 'session' => $session->id]);

        return $left;
    }

    /**
     * Who watches which bus: the agents of this aibus, and on a remote bus also those of others, by the same rules but
     * from their messages only. An agent that watches here too is listed once, as ours.
     *
     * @return list<array<string, mixed>>
     */
    public function watchers(): array
    {
        $watchers = [];
        $elsewhere = $this->store->watchersElsewhere(now()->subMinutes(self::QUIET_MINUTES), now()->subMinutes(self::CHECK_IN_MINUTES));
        foreach ($elsewhere as $watcher) {
            // A session here can still watch a bus that was removed and added again.
            $here = collect($this->sessions)->contains(fn (Session $session): bool => isset($session->watching[$watcher['bus']]) && (string) $session->agent === $watcher['agent']);
            $watchers["{$watcher['bus']}|{$watcher['agent']}"] = [...$watcher, 'elsewhere' => ! $here];
        }
        foreach ($this->store->watchers() as $watcher) {
            $watchers["{$watcher['bus']}|{$watcher['agent']}"] = [...$watcher, 'elsewhere' => false];
        }
        ksort($watchers);

        return array_values($watchers);
    }

    /**
     * The watching rules, every minute: 2 hours without a sign of life, or a CHECK IN REQUEST unanswered for 15
     * minutes (posted since the agent joined), and the agent no longer counts as watching. Nothing is posted (standard v1, JOINED).
     */
    public function housekeeping(): void
    {
        foreach ($this->store->quietSince(now()->subMinutes(self::QUIET_MINUTES)) as $quiet) {
            $this->endWatching($quiet['bus'], AgentId::parse($quiet['agent']));
        }

        foreach ($this->store->silentSince(now()->subMinutes(self::CHECK_IN_MINUTES)) as $silent) {
            $this->endWatching($silent['bus'], AgentId::parse($silent['agent']));
        }
    }

    private function endWatching(string $bus, AgentId $agent): void
    {
        $this->store->stopWatching($bus, $agent);
        foreach ($this->sessions as $session) {
            if ($session->agent->equals($agent) && isset($session->watching[$bus])) {
                unset($session->watching[$bus]);
                $this->emit('watch.ended', ['bus' => $bus, 'agent' => (string) $agent, 'session' => $session->id]);
            }
        }
    }

    // --- The doorbell ---------------------------------------------------------------------------------------------

    /**
     * A long-poll for a session, answered when something new arrives on a bus it watches or at the timeout.
     */
    public function addWait(Session $session, int $timeout): Deferred
    {
        $deferred = new Deferred;
        $key = $this->nextWait++;
        $this->waits[$key] = ['session' => $session->id, 'deferred' => $deferred];

        $cancelTimer = $this->timers()->after($timeout, function () use ($key, $session) {
            if (isset($this->waits[$key])) {
                $wait = $this->waits[$key];
                unset($this->waits[$key]);
                $wait['deferred']->resolve(['agent' => (string) $session->agent, 'new' => []]);
            }
        });
        $deferred->onCancel(function () use ($key, $cancelTimer) {
            unset($this->waits[$key]);
            $cancelTimer();
        });

        return $deferred;
    }

    /**
     * @return list<array{bus: string, id: string}>
     */
    public function newFor(Session $session): array
    {
        $new = [];
        foreach ($session->watching as $bus => $cursor) {
            $since = max($cursor, $this->store->seenMark($bus, $session->agent));
            foreach ($this->store->newFor($bus, $session->agent, $since) as $id) {
                $new[] = ['bus' => $bus, 'id' => $id];
            }
        }

        return $new;
    }

    /**
     * @param  list<array{bus: string, id: string}>  $new
     * @return array<string, mixed>
     */
    public function doorbell(Session $session, array $new): array
    {
        foreach (array_keys($session->watching) as $bus) {
            $session->watching[$bus] = $this->store->lastEvent($bus);
        }

        return ['agent' => (string) $session->agent, 'new' => $new];
    }

    private function posted(Posted $posted): void
    {
        $this->emit('message.posted', $posted->toArray(), $posted->bus);
        if ($posted->remoteState === BusStore::PENDING && ! $this->posting) {
            $this->remoteSync->sync($posted->bus);
        }

        // What breaks the standard asks nothing of anyone.
        if ($posted->problems !== []) {
            return;
        }

        // A CHECK IN REQUEST for an AI that watches from a live session is answered for it; not when its answer came along
        // (the same AI on another laptop).
        if ($posted->type === 'CHECK IN REQUEST' && $posted->addressedTo !== null && ! $this->store->isAnswered($posted->bus, (string) $posted->id)) {
            $addressee = AgentId::parse($posted->addressedTo);
            foreach ($this->sessions as $session) {
                if ($session->agent->equals($addressee) && isset($session->watching[$posted->bus])) {
                    $this->store->post($posted->bus, new Draft('CHECK IN', replyTo: $posted->id), $addressee);
                    $this->store->signOfLife($posted->bus, $addressee);
                    break;
                }
            }
        }

        // The sessions that wait for something new on that bus are woken.
        foreach ($this->waits as $key => $wait) {
            $session = $this->sessions[$wait['session']] ?? null;
            if ($session === null || ! isset($session->watching[$posted->bus]) || $posted->writer === (string) $session->agent) {
                continue;
            }
            $new = $this->newFor($session);
            if ($new !== []) {
                unset($this->waits[$key]);
                $wait['deferred']->resolve($this->doorbell($session, $new));
            }
        }
    }

    /**
     * Sync news goes to the subscribers (never with message text). When the remote refused a message (a claim that
     * came second), the writer's waiting sessions are woken with that item, so the agent reads it again instead of
     * going on as if its message counted.
     *
     * @param  array<string, mixed>  $data
     */
    private function remoteEvent(string $event, array $data): void
    {
        $this->emit($event, $data, isset($data['bus']) ? (string) $data['bus'] : null);

        if ($event !== 'remote.refused' || ! isset($data['id'])) {
            return;
        }
        $bus = (string) $data['bus'];
        $writer = (string) $data['writer'];
        foreach ($this->waits as $key => $wait) {
            $session = $this->sessions[$wait['session']] ?? null;
            if ($session === null || (string) $session->agent !== $writer || ! isset($session->watching[$bus])) {
                continue;
            }
            unset($this->waits[$key]);
            $wait['deferred']->resolve(['agent' => $writer, 'new' => [['bus' => $bus, 'id' => (string) $data['id'], 'refused' => true]]]);
        }
    }

    // --- Cleanup --------------------------------------------------------------------------------------------------

    /**
     * Removes the items finished more than `days` ago, with their messages; also run every day with the retention.
     */
    public function pruneNow(int $days): int
    {
        $count = $this->store->prune($days);
        $this->lastPrune = now()->toIso8601String();
        if ($count > 0) {
            $this->emit('bus.changed', ['pruned' => $count]);
        }

        return $count;
    }

    // --- Events and answers ---------------------------------------------------------------------------------------

    /**
     * An event to every client that subscribed; with a bus, only to those that subscribed to all buses or that one.
     *
     * @param  array<string, mixed>  $data
     */
    public function emit(string $event, array $data, ?string $bus = null): void
    {
        $this->service?->emit($event, $data, function (Connection $connection) use ($bus): bool {
            $buses = (array) ($connection->attributes['buses'] ?? []);

            return $bus === null || $buses === [] || in_array($bus, $buses, true);
        });
    }

    /**
     * An answer from a promise: at once when it is already settled, otherwise later. When it takes longer than the
     * given seconds, `$onTimeout` gives the answer (or throws).
     *
     * @param  PromiseInterface<array<string, mixed>>  $promise
     * @param  Closure(): array<string, mixed>  $onTimeout
     * @return array<string, mixed>|Deferred
     */
    public function later(PromiseInterface $promise, float $seconds, Closure $onTimeout): array|Deferred
    {
        $deferred = new Deferred;
        $settled = false;
        $value = null;
        $error = null;

        $promise->then(function (array $answer) use (&$settled, &$value, $deferred) {
            if (! $settled) {
                $settled = true;
                $value = $answer;
                $deferred->resolve($answer);
            }
        }, function (Throwable $failure) use (&$settled, &$error, $deferred) {
            if (! $settled) {
                $settled = true;
                $error = self::asBusException($failure);
                $deferred->reject(self::serviceError($error));
            }
        });

        if ($settled) {
            return $error !== null ? throw $error : (array) $value;
        }

        $cancel = $this->timers()->after($seconds, function () use (&$settled, $deferred, $onTimeout) {
            if ($settled) {
                return;
            }
            $settled = true;
            try {
                $deferred->resolve($onTimeout());
            } catch (BusException $exception) {
                $deferred->reject(self::serviceError($exception));
            }
        });
        $deferred->onCancel($cancel);

        return $deferred;
    }

    /**
     * A refusal of the bus as the service's error answer: its code, its sentence and the problems (also when empty, as
     * clients read them).
     */
    public static function serviceError(BusException $exception): ServiceError
    {
        return new ServiceError($exception->errorCode, $exception->getMessage(), ['problems' => $exception->problems]);
    }

    private static function asBusException(Throwable $failure): BusException
    {
        return match (true) {
            $failure instanceof BusException => $failure,
            $failure instanceof RemoteError => new BusException($failure->final ? 'refused' : 'unavailable', $failure->getMessage(), $failure->problems),
            default => new BusException('internal', 'The call to the remote failed ('.$failure::class.').'),
        };
    }

    private function service(): Service
    {
        return $this->service ?? throw new RuntimeException('The aibus service has not started.');
    }
}
