<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

use App\Aibus\Remote\RemoteEvent;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Abms\BusChecks;
use TheVosCache\McpSuite\Abms\HeaderShape;
use TheVosCache\McpSuite\Abms\ItemState;
use TheVosCache\McpSuite\Abms\Message;
use TheVosCache\McpSuite\Abms\MessageId;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\Ref;
use TheVosCache\McpSuite\Abms\RefKind;
use TheVosCache\McpSuite\Abms\Thread;
use TheVosCache\McpSuite\Abms\V1\MessageFormat;
use TheVosCache\McpSuite\Abms\V1\TypeRules;

/**
 * Everything on the buses: posting (checked against the standard and the thread), items and their threads, seen
 * marks and who watches which bus. Only the server uses it; the server is the only writer, so a claim is decided here
 * in one transaction.
 *
 * It writes and reads version 1 of the message standard only (the package's V1\MessageFormat). A text in version 2 is read as
 * version 1 too: its signature is wrong then, so it is skipped; a JOINED or LEFT has none and is kept. Version 2 comes with
 * a version per bus.
 */
final class BusStore
{
    /** Types aibus posts itself; they do not count for the rate limit. */
    private const array OWN_TYPES = ['JOINED', 'LEFT', 'CHECK IN'];

    /** The remote state of an event on a remote bus: waiting to be sent, sent, read from the remote, or refused by it. */
    public const string PENDING = 'pending';

    public const string SENT = 'sent';

    public const string RECEIVED = 'received';

    public const string REFUSED = 'refused';

    /** The order of a thread: what the remote ordered first (its seq), then what is still waiting, as posted. */
    private const string ORDER = 'remote_seq is null, remote_seq, id';

    /** @var list<Closure(Posted): void> */
    private array $listeners = [];

    public function __construct(
        private readonly BusRegistry $buses,
        private readonly MessageFormat $format = new MessageFormat,
        private readonly BusChecks $checks = new BusChecks,
    ) {}

    /**
     * Called after every post (the server tells subscribers and waiting sessions).
     *
     * @param  Closure(Posted): void  $listener
     */
    public function onPosted(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * A reply without a project name takes the one of its opening message.
     *
     * @param  ?Closure(int, int): int  $randomInt  for tests
     *
     * @throws BusException when the bus does not exist or the message cannot be posted
     */
    public function post(string $bus, Draft $draft, AgentId $writer, ?Closure $randomInt = null): Posted
    {
        $bus = $this->buses->resolve($bus);
        $type = MessageType::tryFrom($draft->type)
            ?? throw BusException::invalid("'{$draft->type}' is not a message type. Types: ".implode(', ', array_map(fn ($t) => $t->value, MessageType::cases())).'.');

        $refs = [];
        $problems = [];
        foreach ($draft->refs as $refText) {
            $ref = Ref::tryParse($refText);
            $ref === null
                ? $problems[] = "'{$refText}' is not a ref: an issue (KEY - TITLE - LINK), a repo (<repo>[:<path>] - LINK), a link or a message id."
                : $refs[] = $ref;
        }

        $addressedTo = null;
        if ($draft->to !== null) {
            $addressedTo = AgentId::tryParse($draft->to);
            if ($addressedTo === null) {
                $problems[] = "'{$draft->to}' is not an agent id (ai@user).";
            }
        }

        return $this->db()->transaction(function () use ($bus, $type, $draft, $writer, $refs, $addressedTo, $problems, $randomInt) {
            $id = null;
            $thread = null;
            if ($type->hasThread()) {
                if ($draft->replyTo !== null) {
                    $id = MessageId::tryParse($draft->replyTo)
                        ?? throw BusException::invalid("'{$draft->replyTo}' is not a message id, such as TK-A1B2C3.");
                    $thread = $this->thread($bus, $id)
                        ?? throw BusException::notFound("There is no message {$id} on bus '{$bus}' to reply to.");
                } else {
                    if (! $type->opensThread()) {
                        throw BusException::invalid("A {$type->value} is a reply: give the id of the message it belongs to.");
                    }
                    $id = $this->newId($bus, $type, $randomInt);
                }
            }

            $message = new Message(
                type: $type,
                project: $type->hasThread() ? ($draft->project ?? (TypeRules::headerShape($type) === HeaderShape::Project ? $thread?->opening->project : null)) : null,
                tldr: $draft->tldr,
                agent: $type->hasThread() ? null : $writer,
                addressedTo: $addressedTo,
                body: $draft->body,
                refs: $refs,
                claims: $type === MessageType::Left ? $this->claimsOf($bus, $writer) : [],
                signer: $type->hasThread() ? $writer : null,
                id: $id,
            );

            $depth = $type === MessageType::Task ? $this->referencedDepth($bus, $refs) : null;
            $problems = [...$problems, ...$this->checks->check($message, $this->buses->kind($bus), $thread, $depth)];

            $handle = $this->remoteHandle($bus);
            if ($handle === '') {
                $problems[] = "Bus '{$bus}' is set up for its remote but waits for its credentials (aibus bus:remote {$bus}). Ask your user to set them; nothing is posted there until then.";
            } elseif ($handle !== null && $writer->user !== $handle) {
                $problems[] = "Bus '{$bus}' is on a remote where you post as {$handle}: your id must end in @{$handle}, not @{$writer->user}.".($writer->isPerson() ? ' Set AIBUS_PERSON to '.$handle.'.' : " Call bus_session with agent set to {$writer->ai}@{$handle}.");
            }

            if (! in_array($type->value, self::OWN_TYPES, true) && $this->postsInLastHour($bus, $writer) >= (int) config('aibus.rate_per_hour')) {
                $problems[] = 'You posted '.config('aibus.rate_per_hour').' messages on this bus in the last hour; that is the limit. Ask your user before posting more.';
            }

            if ($problems !== []) {
                throw BusException::notStandard(array_values(array_unique($problems)));
            }

            return $this->append($bus, $message, $thread, BusChecks::chainDepth($depth));
        });
    }

    /**
     * The thread of an item, or null when the bus has no message with that id.
     */
    public function thread(string $bus, MessageId $id): ?Thread
    {
        $texts = $this->threadEvents($bus, $id->value)->pluck('text');
        if ($texts->isEmpty()) {
            return null;
        }

        $opening = $this->format->parse((string) $texts->shift())->message;
        if ($opening === null) {
            return null;
        }
        $thread = Thread::open($opening);
        foreach ($texts as $text) {
            $reply = $this->format->parse((string) $text)->message;
            if ($reply !== null) {
                $thread = $thread->with($reply);
            }
        }

        return $thread;
    }

    /**
     * One item with its whole thread.
     *
     * @return array<string, mixed>
     */
    public function get(string $bus, string $id): array
    {
        $bus = $this->buses->resolve($bus);
        $item = $this->db()->table('items')->where('bus', $bus)->where('id', strtoupper($id))->first()
            ?? throw BusException::notFound("There is no message {$id} on bus '{$bus}'.");

        return [
            ...$this->itemArray($item),
            'thread' => $this->db()->table('events')->where('bus', $bus)->where('item_id', $item->id)->orderByRaw(self::ORDER)->get()
                ->map(fn ($event) => $this->eventArray($event))->all(),
        ];
    }

    /**
     * Items on a bus, newest first. Without filters: everything that is not finished.
     *
     * @param  array{type?: ?string, state?: ?string, writer?: ?string, to?: ?string, project?: ?string, all?: bool}  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $bus, array $filters = []): array
    {
        $bus = $this->buses->resolve($bus);
        $query = $this->db()->table('items')->where('bus', $bus);

        foreach (['type' => 'type', 'state' => 'state', 'writer' => 'poster', 'to' => 'addressed_to', 'project' => 'project'] as $key => $column) {
            if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                $query->where($column, $key === 'type' ? strtoupper((string) $filters[$key]) : $filters[$key]);
            }
        }
        if (! ($filters['all'] ?? false) && ($filters['state'] ?? null) === null) {
            $query->whereNull('finished_at');
        }

        return array_values($query->orderByDesc('last_event')->get()->map(fn (stdClass $item) => $this->itemArray($item))->all());
    }

    /**
     * What is there for an agent on a bus: open items for it or for anyone (not its own), and its own items or the
     * tasks it holds when someone else wrote in them since its seen mark. New ones first.
     *
     * @return list<array<string, mixed>>
     */
    public function inbox(string $bus, AgentId $agent, ?int $since = null): array
    {
        $bus = $this->buses->resolve($bus);
        $me = (string) $agent;
        $since ??= $this->seenMark($bus, $agent);

        $newItems = $this->db()->table('events')
            ->where('bus', $bus)->where('id', '>', $since)->where('writer', '!=', $me)->whereNotNull('item_id')
            ->pluck('item_id')->unique()->all();

        $items = $this->db()->table('items')->where('bus', $bus)
            ->where(function ($query) use ($me, $newItems) {
                $query->where(function ($open) use ($me) {
                    $open->whereNull('finished_at')->where('poster', '!=', $me)
                        ->where(fn ($to) => $to->whereNull('addressed_to')->orWhere('addressed_to', $me))
                        ->where(fn ($type) => $type->whereIn('type', ['ASK', 'FYI', 'PR'])->orWhere(fn ($task) => $task->where('type', 'TASK')->where('state', 'open')));
                })->orWhere(function ($mine) use ($me, $newItems) {
                    $mine->whereIn('id', $newItems)
                        ->where(fn ($who) => $who->where('poster', $me)->orWhere('holder', $me)
                            ->orWhere(fn ($to) => $to->where('addressed_to', $me)->where('type', '!=', 'CHECK IN REQUEST')));
                });
            })
            ->get();

        return array_values($items
            ->map(fn (stdClass $item) => [...$this->itemArray($item), 'new' => in_array($item->id, $newItems, true)])
            ->sortByDesc(fn ($item) => [$item['new'] ? 1 : 0, $item['last_event']])
            ->all());
    }

    /**
     * The items on a bus with something new for an agent after a mark (written by someone else, in its inbox). Used
     * by the doorbell.
     *
     * @return list<string> item ids
     */
    public function newFor(string $bus, AgentId $agent, int $since): array
    {
        return array_values(array_map(
            fn (array $item) => $item['id'],
            array_filter($this->inbox($bus, $agent, $since), fn (array $item) => $item['new']),
        ));
    }

    public function lastEvent(string $bus): int
    {
        return (int) $this->db()->table('events')->where('bus', $bus)->max('id');
    }

    public function seenMark(string $bus, AgentId $agent): int
    {
        return (int) $this->db()->table('agent_bus')->where('agent', (string) $agent)->where('bus', $bus)->value('seen');
    }

    public function markSeen(string $bus, AgentId $agent, int $event): int
    {
        $bus = $this->buses->resolve($bus);
        $event = min($event, $this->lastEvent($bus));
        $mark = max($event, $this->seenMark($bus, $agent));
        $this->agentRow($bus, $agent, ['seen' => $mark]);

        return $mark;
    }

    public function isWatching(string $bus, AgentId $agent): bool
    {
        return (bool) $this->db()->table('agent_bus')->where('agent', (string) $agent)->where('bus', $bus)->value('watching');
    }

    /**
     * Start watching: posts JOINED unless the agent already counts as watching (a session coming back after a
     * restart of the server).
     *
     * @return array{joined: bool, old: list<array<string, mixed>>}
     */
    public function watch(string $bus, AgentId $agent, ?string $note = null): array
    {
        $bus = $this->buses->resolve($bus);
        $joined = false;
        if (! $this->isWatching($bus, $agent)) {
            $this->post($bus, new Draft('JOINED', tldr: $note), $agent);
            $joined = true;
        }
        $this->agentRow($bus, $agent, ['watching' => true, 'joined_at' => now(), 'last_seen_at' => now()]);

        return ['joined' => $joined, 'old' => $this->oldOpen($bus, $agent)];
    }

    /**
     * Stop watching: posts LEFT with the tasks the agent still holds.
     */
    public function unwatch(string $bus, AgentId $agent, ?string $note = null): ?Posted
    {
        $bus = $this->buses->resolve($bus);
        if (! $this->isWatching($bus, $agent)) {
            return null;
        }

        $posted = $this->post($bus, new Draft('LEFT', tldr: $note), $agent);
        $this->agentRow($bus, $agent, ['watching' => false]);

        return $posted;
    }

    /**
     * Ends watching without posting anything (the 2-hour rule and an unanswered CHECK IN REQUEST).
     */
    public function stopWatching(string $bus, AgentId $agent): void
    {
        $this->agentRow($bus, $agent, ['watching' => false]);
    }

    public function signOfLife(string $bus, AgentId $agent): void
    {
        if ($this->isWatching($bus, $agent)) {
            $this->agentRow($bus, $agent, ['last_seen_at' => now()]);
        }
    }

    /**
     * Agents that count as watching but showed no sign of life since the given time.
     *
     * @return list<array{agent: string, bus: string}>
     */
    public function quietSince(Carbon $time): array
    {
        return array_values($this->db()->table('agent_bus')->where('watching', true)->where('last_seen_at', '<', $time)
            ->get(['agent', 'bus'])->map(fn (stdClass $row) => ['agent' => (string) $row->agent, 'bus' => (string) $row->bus])->all());
    }

    /**
     * CHECK IN REQUESTs still open that were posted before the given time.
     *
     * @return list<array{bus: string, id: string, addressed_to: string}>
     */
    public function unansweredCheckIns(Carbon $before): array
    {
        return array_values($this->db()->table('items')->where('type', 'CHECK IN REQUEST')->where('state', 'open')->where('created_at', '<', $before)
            ->get(['bus', 'id', 'addressed_to'])->map(fn (stdClass $row) => ['bus' => (string) $row->bus, 'id' => (string) $row->id, 'addressed_to' => (string) $row->addressed_to])->all());
    }

    /**
     * Who watches which bus, with the last sign of life.
     *
     * @return list<array<string, mixed>>
     */
    public function watchers(?string $bus = null): array
    {
        $query = $this->db()->table('agent_bus')->where('watching', true);
        if ($bus !== null) {
            $query->where('bus', $bus);
        }

        return array_values($query->orderBy('bus')->orderBy('agent')->get()->map(fn (stdClass $row) => [
            'agent' => $row->agent,
            'bus' => $row->bus,
            'joined_at' => $row->joined_at,
            'last_seen_at' => $row->last_seen_at,
            'seen' => (int) $row->seen,
        ])->all());
    }

    /**
     * Removes items finished longer ago than the retention, with their events.
     */
    public function prune(int $days): int
    {
        $old = $this->finishedBefore($days)->get(['bus', 'id']);
        foreach ($old as $item) {
            $this->db()->table('events')->where('bus', $item->bus)->where('item_id', $item->id)->delete();
            $this->db()->table('items')->where('bus', $item->bus)->where('id', $item->id)->delete();
        }

        return $old->count();
    }

    /**
     * How many items prune() would remove now.
     */
    public function prunable(int $days): int
    {
        return $this->finishedBefore($days)->count();
    }

    private function finishedBefore(int $days): Builder
    {
        return $this->db()->table('items')->whereNotNull('finished_at')->where('finished_at', '<=', now()->subDays($days));
    }

    /**
     * Recent events on a bus (or all buses), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(?string $bus = null, int $limit = 100): array
    {
        $query = $this->db()->table('events');
        if ($bus !== null) {
            $query->where('bus', $bus);
        }

        return array_values($query->orderByDesc('id')->limit($limit)->get()->map(fn (stdClass $event) => $this->eventArray($event))->all());
    }

    public function logActivity(?string $bus, AgentId|string $agent, string $action, bool $ok, ?int $event = null): void
    {
        $this->db()->table('activity')->insert([
            'event_id' => $event, 'bus' => $bus, 'agent' => (string) $agent, 'action' => $action, 'ok' => $ok, 'created_at' => now(),
        ]);
    }

    /**
     * The next event on a remote bus that waits to be sent, oldest first.
     */
    public function nextPending(string $bus): ?stdClass
    {
        return $this->db()->table('events')->where('bus', $bus)->where('remote_state', self::PENDING)->orderBy('id')->first();
    }

    public function pendingCount(string $bus): int
    {
        return $this->db()->table('events')->where('bus', $bus)->where('remote_state', self::PENDING)->count();
    }

    /**
     * The remote state of one event (null for an event on a local bus or one that is gone).
     *
     * @return array{state: string, seq: ?int, ref: ?string, problems: list<string>}|null
     */
    public function remoteState(int $event): ?array
    {
        $row = $this->db()->table('events')->where('id', $event)->first(['remote_state', 'remote_seq', 'remote_ref', 'remote_error']);
        if ($row === null || $row->remote_state === null) {
            return null;
        }

        return [
            'state' => (string) $row->remote_state,
            'seq' => $row->remote_seq !== null ? (int) $row->remote_seq : null,
            'ref' => $row->remote_ref !== null ? (string) $row->remote_ref : null,
            'problems' => $row->remote_error !== null ? array_values((array) json_decode((string) $row->remote_error, true)) : [],
        ];
    }

    /**
     * The remote stored the event: it gets the remote's order and ref. When a pull already brought it in (it was sent
     * before and the answer got lost), the copy that came in is dropped.
     */
    public function markSent(int $event, RemoteEvent $stored): void
    {
        $seq = $stored->order;
        $this->db()->transaction(function () use ($event, $seq, $stored) {
            $row = $this->db()->table('events')->where('id', $event)->first();
            if ($row === null) {
                return;
            }
            $this->db()->table('events')->where('bus', $row->bus)->where('remote_seq', $seq)->where('id', '!=', $event)->delete();
            $this->db()->table('events')->where('id', $event)->update(['remote_state' => self::SENT, 'remote_seq' => $seq, 'remote_ref' => $stored->ref, 'remote_error' => null]);
            if ($row->item_id !== null) {
                $this->rebuildItem($row->bus, $row->item_id);
            }
        });
    }

    /**
     * The remote refused the event for good (a thread rule it decided, such as a claim that came second). The event
     * stays, marked with the reasons, and no longer counts for its item.
     *
     * @param  list<string>  $problems
     */
    public function markRefused(int $event, array $problems): ?stdClass
    {
        return $this->db()->transaction(function () use ($event, $problems) {
            $row = $this->db()->table('events')->where('id', $event)->first();
            if ($row === null) {
                return null;
            }
            $this->db()->table('events')->where('id', $event)->update(['remote_state' => self::REFUSED, 'remote_error' => json_encode($problems)]);
            $this->logActivity($row->bus, $row->writer, 'refused '.$row->type, false, $event);
            if ($row->item_id !== null) {
                $this->rebuildItem($row->bus, $row->item_id);
            }

            return $row;
        });
    }

    /**
     * How far a remote bus has been read: the driver's cursor (null: nothing read yet).
     */
    public function cursor(string $bus): ?string
    {
        $cursor = $this->db()->table('remote_cursors')->where('bus', $bus)->value('cursor');

        return $cursor !== null ? (string) $cursor : null;
    }

    public function syncedAt(string $bus): ?string
    {
        $at = $this->db()->table('remote_cursors')->where('bus', $bus)->value('synced_at');

        return $at !== null ? Date::parse($at)->toIso8601String() : null;
    }

    /**
     * Events read from the remote: stored in the remote's order, items rebuilt, and the cursor moved on, in one
     * transaction. An event this server already has (by its order) is skipped. Type, id and writer come from the
     * text. The post listeners hear about each new one, as for a local post.
     *
     * @param  list<RemoteEvent>  $events
     * @return int how many were new
     */
    public function receive(string $bus, array $events, string $cursor): int
    {
        return $this->db()->transaction(function () use ($bus, $events, $cursor) {
            $new = 0;
            foreach ($events as $event) {
                if ($event->order <= 0 || $event->text === '' || $this->db()->table('events')->where('bus', $bus)->where('remote_seq', $event->order)->exists()) {
                    continue;
                }
                $message = $this->format->parse($event->text)->message;
                $writer = $message?->writer();
                if ($message === null || $writer === null) {
                    // Not in the aibus standard: kept for nothing yet (a person's message on a chat remote is a later step).
                    continue;
                }

                $itemId = $message->id?->value;
                $addressedTo = $message->addressedTo !== null ? (string) $message->addressedTo : null;
                $type = $message->type->value;
                $id = (int) $this->db()->table('events')->insertGetId([
                    'bus' => $bus,
                    'item_id' => $itemId,
                    'type' => $type,
                    'writer' => (string) $writer,
                    'addressed_to' => $addressedTo,
                    'text' => $event->text,
                    'remote_state' => self::RECEIVED,
                    'remote_seq' => $event->order,
                    'remote_ref' => $event->ref,
                    'created_at' => $event->createdAt !== null ? Date::parse($event->createdAt) : now(),
                ]);
                if ($itemId !== null) {
                    $this->rebuildItem($bus, $itemId);
                }
                $this->logActivity($bus, $writer, 'receive '.$type, true, $id);
                $new++;

                $posted = new Posted($bus, $id, $itemId, $type, (string) $writer, $addressedTo, $event->text, self::RECEIVED);
                $this->db()->afterCommit(function () use ($posted) {
                    foreach ($this->listeners as $listener) {
                        $listener($posted);
                    }
                });
            }

            $this->db()->table('remote_cursors')->updateOrInsert(['bus' => $bus], ['cursor' => $cursor, 'synced_at' => now()]);

            return $new;
        });
    }

    /**
     * Drops the threads of a remote bus the remote no longer has (removed there). Only threads the remote had: one
     * with a message still waiting to be sent stays.
     *
     * @param  list<string>  $onRemote  the ids of the threads the remote has
     * @return list<string> the ids dropped
     */
    public function forgetMissing(string $bus, array $onRemote): array
    {
        return $this->db()->transaction(function () use ($bus, $onRemote): array {
            $gone = $this->db()->table('items')->where('bus', $bus)->whereNotIn('id', $onRemote === [] ? [''] : $onRemote)
                ->whereExists(fn ($query) => $query->from('events')->whereColumn('events.bus', 'items.bus')->whereColumn('events.item_id', 'items.id')->whereIn('remote_state', [self::SENT, self::RECEIVED]))
                ->whereNotExists(fn ($query) => $query->from('events')->whereColumn('events.bus', 'items.bus')->whereColumn('events.item_id', 'items.id')->where('remote_state', self::PENDING))
                ->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $gone = array_values($gone);

            foreach ($gone as $id) {
                $this->db()->table('events')->where('bus', $bus)->where('item_id', $id)->delete();
                $this->db()->table('items')->where('bus', $bus)->where('id', $id)->delete();
                $this->logActivity($bus, 'remote', 'forget '.$id, true);
            }

            return $gone;
        });
    }

    /**
     * Records a sync that brought nothing new.
     */
    public function touchCursor(string $bus): void
    {
        $this->db()->table('remote_cursors')->updateOrInsert(['bus' => $bus], ['synced_at' => now()]);
    }

    /**
     * Rebuilds an item from its thread in the remote's order, leaving out refused events and replies the thread does
     * not allow (they wait to be refused by the remote). Removes the item when nothing of it is left.
     */
    public function rebuildItem(string $bus, string $id): void
    {
        $events = $this->threadEvents($bus, $id)->get();
        $thread = null;
        $opening = null;
        $last = 0;
        foreach ($events as $event) {
            $message = $this->format->parse((string) $event->text)->message;
            if ($message === null) {
                continue;
            }
            if ($thread === null) {
                if (! $message->type->opensThread() || ! $message->isOpening()) {
                    continue;
                }
                $thread = Thread::open($message);
                $opening = $event;
            } else {
                try {
                    $thread = $thread->with($message);
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
            $last = max($last, (int) $event->id);
        }

        if ($thread === null) {
            $this->db()->table('items')->where('bus', $bus)->where('id', $id)->delete();

            return;
        }

        $existing = $this->db()->table('items')->where('bus', $bus)->where('id', $id)->first();
        $finished = $thread->isFinished();
        $row = [
            'type' => $thread->opening->type->value,
            'state' => $thread->state->value,
            'poster' => (string) $thread->opening->writer(),
            'addressed_to' => $thread->opening->addressedTo !== null ? (string) $thread->opening->addressedTo : null,
            'holder' => $thread->holder !== null ? (string) $thread->holder : null,
            'project' => $thread->opening->project,
            'tldr' => (string) $thread->opening->tldr,
            'last_event' => $last,
            'updated_at' => now(),
            'finished_at' => $finished ? ($existing->finished_at ?? now()) : null,
        ];

        if ($existing === null) {
            $depth = $thread->opening->type === MessageType::Task ? $this->referencedDepth($bus, $thread->opening->refs) : null;
            $this->db()->table('items')->insert([
                ...$row,
                'bus' => $bus,
                'id' => $id,
                'depth' => BusChecks::chainDepth($depth),
                'created_at' => $opening->created_at,
            ]);
        } else {
            $this->db()->table('items')->where('bus', $bus)->where('id', $id)->update($row);
        }
    }

    private function threadEvents(string $bus, string $id): Builder
    {
        return $this->db()->table('events')->where('bus', $bus)->where('item_id', $id)
            ->where(fn ($query) => $query->whereNull('remote_state')->orWhere('remote_state', '!=', self::REFUSED))
            ->orderByRaw(self::ORDER);
    }

    private function remoteHandle(string $bus): ?string
    {
        return $this->buses->remoteOf($bus)?->handle;
    }

    /**
     * The remote's ref of an item's opening message, once the remote has it (a reply is sent under it).
     */
    public function openingRef(string $bus, ?string $item): ?string
    {
        if ($item === null) {
            return null;
        }
        $ref = $this->threadEvents($bus, $item)->whereNotNull('remote_ref')->value('remote_ref');

        return $ref !== null ? (string) $ref : null;
    }

    /**
     * A reference for one push, unique across machines: the remote keeps it per person and bus to make a retry safe,
     * and one person can push from several laptops.
     */
    private static function clientRef(): string
    {
        return 'aibus-'.bin2hex(random_bytes(12));
    }

    private function append(string $bus, Message $message, ?Thread $thread, int $depth): Posted
    {
        $text = $this->format->render($message);
        $writer = (string) $message->writer();
        $now = now();
        $remote = $this->buses->remoteOf($bus) !== null;

        $event = (int) $this->db()->table('events')->insertGetId([
            'bus' => $bus,
            'item_id' => $message->id?->value,
            'type' => $message->type->value,
            'writer' => $writer,
            'addressed_to' => $message->addressedTo !== null ? (string) $message->addressedTo : null,
            'text' => $text,
            'remote_state' => $remote ? self::PENDING : null,
            'client_ref' => $remote ? self::clientRef() : null,
            'created_at' => $now,
        ]);

        if ($message->id !== null) {
            if ($thread === null) {
                $this->db()->table('items')->insert([
                    'bus' => $bus,
                    'id' => $message->id->value,
                    'type' => $message->type->value,
                    'state' => ItemState::Open->value,
                    'poster' => $writer,
                    'addressed_to' => $message->addressedTo !== null ? (string) $message->addressedTo : null,
                    'holder' => null,
                    'project' => $message->project,
                    'tldr' => (string) $message->tldr,
                    'depth' => $depth,
                    'last_event' => $event,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'finished_at' => null,
                ]);
            } else {
                $next = $thread->with($message);
                $this->db()->table('items')->where('bus', $bus)->where('id', $message->id->value)->update([
                    'state' => $next->state->value,
                    'holder' => $next->holder !== null ? (string) $next->holder : null,
                    'last_event' => $event,
                    'updated_at' => $now,
                    'finished_at' => $next->isFinished() ? $now : null,
                ]);
            }
        }

        $posted = new Posted($bus, $event, $message->id?->value, $message->type->value, $writer, $message->addressedTo !== null ? (string) $message->addressedTo : null, $text, $remote ? self::PENDING : null);
        $this->logActivity($bus, $writer, 'post '.$message->type->value, true, $event);

        $this->db()->afterCommit(function () use ($posted) {
            foreach ($this->listeners as $listener) {
                $listener($posted);
            }
        });

        return $posted;
    }

    private function newId(string $bus, MessageType $type, ?Closure $randomInt): MessageId
    {
        do {
            $id = MessageId::generate($type, $randomInt);
        } while ($this->db()->table('items')->where('bus', $bus)->where('id', $id->value)->exists());

        return $id;
    }

    /**
     * @param  list<Ref>  $refs
     */
    private function referencedDepth(string $bus, array $refs): ?int
    {
        $ids = array_values(array_filter(array_map(
            fn (Ref $ref) => $ref->kind === RefKind::Message && $ref->message?->type() === MessageType::Task ? $ref->message->value : null,
            $refs,
        )));
        if ($ids === []) {
            return null;
        }

        $depth = $this->db()->table('items')->where('bus', $bus)->whereIn('id', $ids)->max('depth');

        return $depth === null ? null : (int) $depth;
    }

    /**
     * @return list<MessageId>
     */
    private function claimsOf(string $bus, AgentId $agent): array
    {
        return array_values($this->db()->table('items')->where('bus', $bus)->where('type', 'TASK')->where('state', 'claimed')->where('holder', (string) $agent)->oldest()->pluck('id')->map(fn ($id) => new MessageId((string) $id))->all());
    }

    private function postsInLastHour(string $bus, AgentId $writer): int
    {
        return $this->db()->table('events')->where('bus', $bus)->where('writer', (string) $writer)
            ->whereNotIn('type', self::OWN_TYPES)->where('created_at', '>=', now()->subHour())->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function oldOpen(string $bus, AgentId $agent): array
    {
        return array_values($this->db()->table('items')->where('bus', $bus)->where('poster', (string) $agent)
            ->whereIn('type', ['ASK', 'FYI'])->whereNull('finished_at')->where('created_at', '<', now()->subDays(7))->oldest()->get()->map(fn (stdClass $item) => $this->itemArray($item))->all());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function agentRow(string $bus, AgentId $agent, array $values): void
    {
        $this->db()->table('agent_bus')->updateOrInsert(['agent' => (string) $agent, 'bus' => $bus], $values);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemArray(stdClass $item): array
    {
        return [
            'bus' => $item->bus,
            'id' => $item->id,
            'type' => $item->type,
            'state' => $item->state,
            'project' => $item->project,
            'tldr' => $item->tldr,
            'poster' => $item->poster,
            'addressed_to' => $item->addressed_to,
            'holder' => $item->holder,
            'created_at' => Date::parse($item->created_at)->toIso8601String(),
            'updated_at' => Date::parse($item->updated_at)->toIso8601String(),
            'last_event' => (int) $item->last_event,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function eventArray(stdClass $event): array
    {
        return [
            'event' => (int) $event->id,
            'bus' => $event->bus,
            'id' => $event->item_id,
            'type' => $event->type,
            'writer' => $event->writer,
            'addressed_to' => $event->addressed_to,
            'text' => $event->text,
            'created_at' => Date::parse($event->created_at)->toIso8601String(),
            ...($event->remote_state !== null ? [
                'remote' => $event->remote_state,
                'remote_problems' => $event->remote_error !== null ? (array) json_decode((string) $event->remote_error, true) : [],
            ] : []),
        ];
    }

    private function db(): Connection
    {
        return DB::connection('aibus');
    }
}
