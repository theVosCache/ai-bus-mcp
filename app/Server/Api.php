<?php

declare(strict_types=1);

namespace App\Server;

use App\Bus\BusException;
use App\Bus\BusRegistry;
use App\Bus\BusStore;
use App\Bus\Draft;
use App\Bus\Posted;
use App\Standard\V1\AgentId;
use Closure;
use Illuminate\Support\Str;

/**
 * The client API of the aibus server (docs/api/v1.md): one method per request, the same for every transport. Keeps the
 * sessions and who watches what in memory; everything else is in the BusStore.
 */
class Api
{
    public const VERSION = 1;

    private const NAME_YOURSELF = 'Tell aibus who you are first: call bus_session with agent set to your id, <ai>@<user> (for example claude@matthijs). It becomes this connection\'s session.';

    private const KINDS = ['mcp', 'wait', 'tui', 'gui', 'cli'];

    /** @var array<int, Connection> */
    private array $connections = [];

    /** @var array<string, Session> */
    private array $sessions = [];

    private readonly string $startedAt;

    private Timers $timers;

    /** When the closed items were last cleaned up. */
    private ?string $lastPrune = null;

    /** @var (Closure(): void)|null what stops the server (set by the server) */
    private ?Closure $stopServer = null;

    /** @var array<int, array{session: string, deferred: Deferred}> long-polls waiting for something new */
    private array $waits = [];

    private int $nextWait = 0;

    /** Watching ends after this long without a sign of life. */
    public const QUIET_MINUTES = 120;

    /** Watching ends when a CHECK IN REQUEST stays unanswered this long. */
    public const CHECK_IN_MINUTES = 15;

    /** The longest a wait may last. */
    public const MAX_WAIT = 3600;

    public function __construct(
        protected readonly BusStore $store,
        protected readonly BusRegistry $buses,
    ) {
        $this->startedAt = now()->toIso8601String();
        $this->store->onPosted(fn (Posted $posted) => $this->posted($posted));
        $this->useTimers(new ManualTimers);
    }

    /**
     * The timers for long-poll timeouts and the watching rules (checked every minute).
     */
    /**
     * @param  Closure(): void  $stop  called after the answer to `server.stop` is sent
     */
    public function onStop(Closure $stop): void
    {
        $this->stopServer = $stop;
    }

    public function useTimers(Timers $timers): void
    {
        $this->timers = $timers;
        $timers->every(60, fn () => $this->housekeeping());
    }

    public function connected(Connection $connection): void
    {
        $this->connections[$connection->id] = $connection;
    }

    /**
     * The connection closed (the client exited, or was killed): every session on it ends and leaves its buses.
     */
    public function disconnected(Connection $connection): void
    {
        foreach ($this->sessionsOf($connection) as $session) {
            $this->closeSession($session);
        }
        unset($this->connections[$connection->id]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Deferred
     *
     * @throws BusException
     */
    public function handle(Connection $connection, string $method, array $params): array|Deferred
    {
        if ($method !== 'hello' && $connection->kind === null) {
            throw BusException::invalid('Send hello first.');
        }

        return match ($method) {
            'hello' => $this->hello($connection, $params),
            'status' => $this->status(),
            'bus.list' => ['buses' => $this->busList()],
            'bus.add' => $this->manageBus($connection, fn () => $this->buses->add((string) ($params['name'] ?? ''))),
            'bus.remove' => $this->manageBus($connection, fn () => $this->buses->remove((string) ($params['name'] ?? ''))),
            'bus.default' => $this->manageBus($connection, fn () => $this->buses->setDefault((string) ($params['name'] ?? ''))),
            'session.open' => $this->openSession($connection, $params),
            'session.resume' => $this->resume($connection, (array) ($params['sessions'] ?? [])),
            'session.list' => ['sessions' => $this->sessionList()],
            'watch' => $this->watch($connection, $params),
            'unwatch' => $this->unwatch($connection, $params),
            'inbox' => $this->inbox($connection, $params),
            'seen' => $this->seen($connection, $params),
            'message.list' => ['items' => $this->store->list($this->busOf($params), $this->filters($params))],
            'message.get' => $this->store->get($this->busOf($params), (string) ($params['id'] ?? '')),
            'message.post', 'message.reply' => $this->post($connection, $method, $params),
            'message.close' => $this->post($connection, 'message.reply', [...$params, 'type' => 'CLOSED', 'tldr' => $params['tldr'] ?? 'Closed']),
            'history' => ['events' => $this->store->history(isset($params['bus']) ? $this->buses->resolve((string) $params['bus']) : null, (int) ($params['limit'] ?? 100))],
            'subscribe' => $this->subscribe($connection, $params),
            'wait' => $this->wait($params),
            'prune' => $this->prune($connection, $params),
            'server.stop' => $this->stop($connection),
            default => $this->extra($connection, $method, $params),
        };
    }

    /**
     * Methods added in later phases.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Deferred
     */
    protected function extra(Connection $connection, string $method, array $params): array|Deferred
    {
        throw BusException::invalid("Unknown method '{$method}'.");
    }

    /**
     * @return array<string, Session>
     */
    public function sessions(): array
    {
        return $this->sessions;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function hello(Connection $connection, array $params): array
    {
        $api = (int) ($params['api'] ?? self::VERSION);
        if ($api !== self::VERSION) {
            throw BusException::invalid('This server speaks API version '.self::VERSION.", not {$api}.");
        }

        $kind = (string) ($params['client'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            throw BusException::invalid("Unknown client kind '{$kind}'. Kinds: ".implode(', ', self::KINDS).'.');
        }

        $person = (string) config('aibus.person');
        $connection->kind = $kind;
        $connection->name = isset($params['name']) ? (string) $params['name'] : null;

        $answer = ['api' => self::VERSION, 'version' => (string) config('app.version'), 'person' => $person];

        if ($kind === 'mcp') {
            // A client the MCP process recognised comes with its AI and gets a session at once. Any other client
            // names itself first with session.open (agent: claude@matthijs).
            $ai = (string) ($params['ai'] ?? '');
            if ($ai !== '') {
                $agent = AgentId::tryParse("{$ai}@{$person}");
                if ($agent === null || $agent->isPerson()) {
                    throw BusException::invalid("'{$ai}' is not an AI name for an agent id.");
                }
                $connection->agent = $agent;
                $session = $this->newSession($connection, $agent);
                $connection->defaultSession = $session->id;
                $answer += ['agent' => (string) $agent, 'session' => $session->id];
            }
        } else {
            $connection->agent = new AgentId(AgentId::PERSON, $person);
            $answer += ['agent' => (string) $connection->agent];
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        return [
            'version' => (string) config('app.version'),
            'pid' => getmypid(),
            'home' => (string) config('aibus.home'),
            'started_at' => $this->startedAt,
            'buses' => $this->busList(),
            'sessions' => $this->sessionList(),
            'watchers' => $this->store->watchers(),
            'prune' => ['days' => (int) config('aibus.retention_days'), 'last_run' => $this->lastPrune],
            'clients' => count($this->connections),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function busList(): array
    {
        $watchers = $this->store->watchers();

        return array_map(fn (array $bus) => [
            ...$bus,
            'watching' => array_values(array_column(array_filter($watchers, fn ($w) => $w['bus'] === $bus['name']), 'agent')),
        ], $this->buses->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function manageBus(Connection $connection, callable $change): array
    {
        if ($connection->isAi()) {
            throw BusException::refused('Buses are managed by the user (aibus bus:* or the TUI), not by an agent.');
        }
        $change();
        $this->emit('bus.changed', ['buses' => $this->busList()]);

        return ['buses' => $this->busList()];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Opens a session. With `agent` the AI names itself (<ai>@<user>, a label like every agent id); without it the
     * session is for the AI the connection said hello as. The first session of a connection becomes its default.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function openSession(Connection $connection, array $params): array
    {
        $this->requireAi($connection);

        $agent = $connection->agent;
        if (isset($params['agent']) && $params['agent'] !== '') {
            $agent = AgentId::tryParse((string) $params['agent']);
            if ($agent === null || $agent->isPerson()) {
                throw BusException::invalid("'{$params['agent']}' is not an agent id: lowercase <ai>@<user>, for example claude@matthijs.");
            }
        }
        if ($agent === null) {
            throw BusException::invalid(self::NAME_YOURSELF);
        }

        $session = $this->newSession($connection, $agent);
        $connection->defaultSession ??= $session->id;

        return ['session' => $session->id, 'agent' => (string) $agent];
    }

    /**
     * After a restart of the server a client opens its sessions again, with the buses they watched. Watching goes on
     * without a new JOINED when the agent still counts as watching.
     *
     * @param  array<int, mixed>  $sessions
     * @return array<string, mixed>
     */
    private function resume(Connection $connection, array $sessions): array
    {
        $this->requireAi($connection);
        $resumed = [];

        foreach ($sessions as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '' || isset($this->sessions[$id])) {
                continue;
            }
            $agent = isset($entry['agent']) ? AgentId::tryParse((string) $entry['agent']) : $connection->agent;
            if ($agent === null) {
                continue;
            }
            $session = new Session($id, $connection->id, $agent);
            $this->sessions[$id] = $session;
            foreach ((array) ($entry['watching'] ?? []) as $bus) {
                try {
                    $this->startWatching($session, (string) $bus);
                } catch (BusException) {
                    // A bus that is gone, or watched by another session now: not resumed.
                }
            }
            $resumed[] = ['id' => $id, 'agent' => (string) $agent, 'watching' => array_keys($session->watching)];
            if (($entry['default'] ?? false) === true) {
                $fresh = $connection->defaultSession !== null ? ($this->sessions[$connection->defaultSession] ?? null) : null;
                if ($fresh !== null && $fresh->id !== $id && $fresh->watching === []) {
                    unset($this->sessions[$fresh->id]);
                }
                $connection->defaultSession = $id;
            }
        }

        return ['sessions' => $resumed];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessionList(): array
    {
        return array_values(array_map(fn (Session $session) => [
            'id' => $session->id,
            'agent' => (string) $session->agent,
            'watching' => array_keys($session->watching),
            'client' => $this->connections[$session->connection]->name ?? null,
        ], $this->sessions));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function watch(Connection $connection, array $params): array
    {
        $session = $this->session($connection, $params);
        $bus = $this->busOf($params);
        $result = $this->startWatching($session, $bus, isset($params['note']) ? (string) $params['note'] : null);

        return [
            'bus' => $bus,
            'session' => $session->id,
            'joined' => $result['joined'],
            'wait_command' => "aibus wait --session={$session->id}",
            'old' => $result['old'],
        ];
    }

    /**
     * @return array{joined: bool, old: list<array<string, mixed>>}
     */
    private function startWatching(Session $session, string $bus, ?string $note = null): array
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

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function unwatch(Connection $connection, array $params): array
    {
        $session = $this->session($connection, $params);
        $bus = $this->busOf($params);
        $left = $this->stopWatching($session, $bus, isset($params['note']) ? (string) $params['note'] : null);

        return ['bus' => $bus, 'left' => $left?->toArray()];
    }

    private function stopWatching(Session $session, string $bus, ?string $note = null): ?Posted
    {
        unset($session->watching[$bus]);
        $stillWatched = false;
        foreach ($this->sessions as $other) {
            if ($other !== $session && $other->agent->equals($session->agent) && isset($other->watching[$bus])) {
                $stillWatched = true;
            }
        }
        if ($stillWatched) {
            return null;
        }

        $left = $this->store->unwatch($bus, $session->agent, $note);
        $this->emit('watch.ended', ['bus' => $bus, 'agent' => (string) $session->agent, 'session' => $session->id]);

        return $left;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function inbox(Connection $connection, array $params): array
    {
        $agent = $this->writer($connection, $params);
        $buses = isset($params['bus']) && $params['bus'] !== '' ? [$this->busOf($params)] : array_column($this->buses->all(), 'name');
        $this->touch($connection, $params);

        $inbox = [];
        foreach ($buses as $bus) {
            $inbox[$bus] = ['items' => $this->store->inbox($bus, $agent), 'last_event' => $this->store->lastEvent($bus)];
        }

        return ['agent' => (string) $agent, 'buses' => $inbox];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function seen(Connection $connection, array $params): array
    {
        $agent = $this->writer($connection, $params);
        $bus = $this->busOf($params);
        $event = isset($params['event']) ? (int) $params['event'] : $this->store->lastEvent($bus);

        return ['bus' => $bus, 'seen' => $this->store->markSeen($bus, $agent, $event)];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function post(Connection $connection, string $method, array $params): array
    {
        $agent = $this->writer($connection, $params);
        $bus = $this->busOf($params);
        $draft = Draft::fromArray($params);

        if ($method === 'message.post' && $draft->replyTo !== null) {
            throw BusException::invalid('message.post starts a new message; use message.reply to reply in a thread.');
        }
        if ($method === 'message.reply' && $draft->replyTo === null) {
            throw BusException::invalid('message.reply needs the id of the message it replies to.');
        }
        if (in_array($draft->type, ['JOINED', 'LEFT', 'CHECK IN'], true)) {
            throw BusException::refused("aibus posts {$draft->type} itself.");
        }

        try {
            $posted = $this->store->post($bus, $draft, $agent);
        } catch (BusException $exception) {
            $this->store->logActivity($bus, $agent, $method, false);
            throw $exception;
        }
        $this->touch($connection, $params);

        return $posted->toArray();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function subscribe(Connection $connection, array $params): array
    {
        $buses = array_map(fn ($bus) => $this->buses->resolve((string) $bus), (array) ($params['buses'] ?? []));
        $connection->subscribed = $buses;

        return ['subscribed' => $buses === [] ? 'all' : $buses];
    }

    private function posted(Posted $posted): void
    {
        $this->emit('message.posted', $posted->toArray(), $posted->bus);
        $this->afterPost($posted);
    }

    /**
     * After a post: answer a CHECK IN REQUEST for an AI that watches from a live session, and wake the sessions that
     * wait for something new on that bus.
     */
    protected function afterPost(Posted $posted): void
    {
        if ($posted->type === 'CHECK IN REQUEST' && $posted->addressedTo !== null) {
            $addressee = AgentId::parse($posted->addressedTo);
            foreach ($this->sessions as $session) {
                if ($session->agent->equals($addressee) && isset($session->watching[$posted->bus])) {
                    $this->store->post($posted->bus, new Draft('CHECK IN', replyTo: $posted->id), $addressee);
                    $this->store->signOfLife($posted->bus, $addressee);
                    break;
                }
            }
        }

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
     * Removes the items finished more than `days` ago (the retention when left out), with their messages. With
     * `dry_run` it only counts them. Only the user prunes.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function prune(Connection $connection, array $params): array
    {
        if ($connection->isAi() || $connection->kind === 'wait') {
            throw BusException::refused('Only the user cleans up closed items (aibus item:prune).');
        }

        $days = max(0, (int) ($params['days'] ?? config('aibus.retention_days')));
        if (($params['dry_run'] ?? false) === true) {
            return ['days' => $days, 'count' => $this->store->prunable($days), 'removed' => false];
        }

        return ['days' => $days, 'count' => $this->pruneNow($days), 'removed' => true];
    }

    /**
     * The cleanup itself, also run by the server every day with the retention.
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

    /**
     * Stops the server. Sessions are not ended: their agents still count as watching and their clients resume them
     * when the server runs again.
     *
     * @return array<string, mixed>
     */
    private function stop(Connection $connection): array
    {
        if ($connection->isAi() || $connection->kind === 'wait') {
            throw BusException::refused('Only the user stops the server (aibus serve:stop).');
        }

        if ($this->stopServer !== null) {
            $this->timers->after(0.1, $this->stopServer);
        }

        return ['stopping' => true, 'pid' => getmypid()];
    }

    /**
     * The doorbell: answers when there is something new for the session on a bus it watches, or at the timeout.
     * Ids only, never content. Every wait is a sign of life.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Deferred
     */
    private function wait(array $params): array|Deferred
    {
        $id = (string) ($params['session'] ?? '');
        if ($id === '') {
            throw BusException::refused(self::NAME_YOURSELF);
        }
        $session = $this->sessions[$id] ?? throw BusException::notFound("There is no session '{$id}' on the server. Watch a bus first (bus_watch); it gives the wait command with the session.");
        if ($session->watching === []) {
            throw BusException::refused("Session '{$id}' watches no bus. Watch a bus first (bus_watch).");
        }

        foreach (array_keys($session->watching) as $bus) {
            $this->store->signOfLife($bus, $session->agent);
        }

        $new = $this->newFor($session);
        if ($new !== []) {
            return $this->doorbell($session, $new);
        }

        $timeout = max(1, min(self::MAX_WAIT, (int) ($params['timeout'] ?? self::MAX_WAIT)));
        $deferred = new Deferred;
        $key = $this->nextWait++;
        $this->waits[$key] = ['session' => $session->id, 'deferred' => $deferred];

        $cancelTimer = $this->timers->after($timeout, function () use ($key, $session) {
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
    private function newFor(Session $session): array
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
    private function doorbell(Session $session, array $new): array
    {
        foreach (array_keys($session->watching) as $bus) {
            $session->watching[$bus] = $this->store->lastEvent($bus);
        }

        return ['agent' => (string) $session->agent, 'new' => $new];
    }

    /**
     * The watching rules, every minute: 2 hours without a sign of life, or a CHECK IN REQUEST unanswered for 15
     * minutes, and the agent no longer counts as watching. Nothing is posted (standard v1, JOINED).
     */
    public function housekeeping(): void
    {
        foreach ($this->store->quietSince(now()->subMinutes(self::QUIET_MINUTES)) as $quiet) {
            $this->endWatching($quiet['bus'], AgentId::parse($quiet['agent']));
        }

        foreach ($this->store->unansweredCheckIns(now()->subMinutes(self::CHECK_IN_MINUTES)) as $request) {
            $agent = AgentId::tryParse($request['addressed_to']);
            if ($agent !== null && $this->store->isWatching($request['bus'], $agent)) {
                $this->endWatching($request['bus'], $agent);
            }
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

    /**
     * @param  array<string, mixed>  $data
     */
    protected function emit(string $event, array $data, ?string $bus = null): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->subscribed === null) {
                continue;
            }
            if ($bus !== null && $connection->subscribed !== [] && ! in_array($bus, $connection->subscribed, true)) {
                continue;
            }
            $connection->push(['event' => $event, 'data' => $data]);
        }
    }

    protected function newSession(Connection $connection, AgentId $agent): Session
    {
        $session = new Session('s-'.Str::lower(Str::random(10)), $connection->id, $agent);
        $this->sessions[$session->id] = $session;
        $this->emit('session.opened', ['session' => $session->id, 'agent' => (string) $session->agent]);

        return $session;
    }

    protected function closeSession(Session $session): void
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
     * @return list<Session>
     */
    protected function sessionsOf(Connection $connection): array
    {
        return array_values(array_filter($this->sessions, fn (Session $session) => $session->connection === $connection->id));
    }

    /**
     * The session a request is for: the one named in `session`, or the connection's default session.
     *
     * @param  array<string, mixed>  $params
     */
    protected function session(Connection $connection, array $params): Session
    {
        $this->requireAi($connection);
        $id = isset($params['session']) && $params['session'] !== '' ? (string) $params['session'] : $connection->defaultSession;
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
    private function writer(Connection $connection, array $params): AgentId
    {
        return $connection->isAi()
            ? $this->session($connection, $params)->agent
            : $connection->agent ?? throw BusException::invalid('Send hello first.');
    }

    /**
     * A tool call is a sign of life for the 2-hour rule.
     *
     * @param  array<string, mixed>  $params
     */
    private function touch(Connection $connection, array $params): void
    {
        if (! $connection->isAi()) {
            return;
        }
        $session = $this->session($connection, $params);
        foreach (array_keys($session->watching) as $bus) {
            $this->store->signOfLife($bus, $session->agent);
        }
    }

    private function requireAi(Connection $connection): void
    {
        if (! $connection->isAi()) {
            throw BusException::refused('Only an AI (an MCP client) has sessions and watches buses.');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    protected function busOf(array $params): string
    {
        return $this->buses->resolve(isset($params['bus']) ? (string) $params['bus'] : null);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function filters(array $params): array
    {
        return array_intersect_key($params, array_flip(['type', 'state', 'writer', 'to', 'project', 'all']));
    }
}
