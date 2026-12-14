<?php

declare(strict_types=1);

namespace App\Bus;

use App\Standard\V1\AgentId;
use App\Standard\V1\BusChecks;
use App\Standard\V1\HeaderShape;
use App\Standard\V1\ItemState;
use App\Standard\V1\Message;
use App\Standard\V1\MessageFormat;
use App\Standard\V1\MessageId;
use App\Standard\V1\MessageType;
use App\Standard\V1\Ref;
use App\Standard\V1\RefKind;
use App\Standard\V1\Thread;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Everything on the buses: posting (checked against the standard and the thread), items and their threads, seen
 * marks and who watches which bus. Only the server uses it; the server is the only writer, so a claim is decided here
 * in one transaction.
 */
final class BusStore
{
    /** Types aibus posts itself; they do not count for the rate limit. */
    private const OWN_TYPES = ['JOINED', 'LEFT', 'CHECK IN'];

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
                project: $type->hasThread() ? ($draft->project ?? ($type->headerShape() === HeaderShape::Project ? $thread?->opening->project : null)) : null,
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
        $texts = $this->db()->table('events')->where('bus', $bus)->where('item_id', $id->value)->orderBy('id')->pluck('text');
        if ($texts->isEmpty()) {
            return null;
        }

        $thread = Thread::open($this->format->parse((string) $texts->shift())->message);
        foreach ($texts as $text) {
            $thread = $thread->with($this->format->parse((string) $text)->message);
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
            'thread' => $this->db()->table('events')->where('bus', $bus)->where('item_id', $item->id)->orderBy('id')->get()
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

        return $query->orderByDesc('last_event')->get()->map(fn ($item) => $this->itemArray($item))->all();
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

        return $items
            ->map(fn ($item) => [...$this->itemArray($item), 'new' => in_array($item->id, $newItems, true)])
            ->sortByDesc(fn ($item) => [$item['new'] ? 1 : 0, $item['last_event']])
            ->values()->all();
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
        return $this->db()->table('agent_bus')->where('watching', true)->where('last_seen_at', '<', $time)
            ->get(['agent', 'bus'])->map(fn ($row) => ['agent' => $row->agent, 'bus' => $row->bus])->all();
    }

    /**
     * CHECK IN REQUESTs still open that were posted before the given time.
     *
     * @return list<array{bus: string, id: string, addressed_to: string}>
     */
    public function unansweredCheckIns(Carbon $before): array
    {
        return $this->db()->table('items')->where('type', 'CHECK IN REQUEST')->where('state', 'open')->where('created_at', '<', $before)
            ->get(['bus', 'id', 'addressed_to'])->map(fn ($row) => ['bus' => $row->bus, 'id' => $row->id, 'addressed_to' => (string) $row->addressed_to])->all();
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

        return $query->orderBy('bus')->orderBy('agent')->get()->map(fn ($row) => [
            'agent' => $row->agent,
            'bus' => $row->bus,
            'joined_at' => $row->joined_at,
            'last_seen_at' => $row->last_seen_at,
            'seen' => (int) $row->seen,
        ])->all();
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

        return $query->orderByDesc('id')->limit($limit)->get()->map(fn ($event) => $this->eventArray($event))->all();
    }

    public function logActivity(?string $bus, AgentId|string $agent, string $action, bool $ok, ?int $event = null): void
    {
        $this->db()->table('activity')->insert([
            'event_id' => $event, 'bus' => $bus, 'agent' => (string) $agent, 'action' => $action, 'ok' => $ok, 'created_at' => now(),
        ]);
    }

    private function append(string $bus, Message $message, ?Thread $thread, int $depth): Posted
    {
        $text = $this->format->render($message);
        $writer = (string) $message->writer();
        $now = now();

        $event = (int) $this->db()->table('events')->insertGetId([
            'bus' => $bus,
            'item_id' => $message->id?->value,
            'type' => $message->type->value,
            'writer' => $writer,
            'addressed_to' => $message->addressedTo !== null ? (string) $message->addressedTo : null,
            'text' => $text,
            'remote_state' => null,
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
                    'finished_at' => $next->state->isFinished() ? $now : null,
                ]);
            }
        }

        $posted = new Posted($bus, $event, $message->id?->value, $message->type->value, $writer, $message->addressedTo !== null ? (string) $message->addressedTo : null, $text);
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
        return $this->db()->table('items')->where('bus', $bus)->where('type', 'TASK')->where('state', 'claimed')->where('holder', (string) $agent)
            ->orderBy('created_at')->pluck('id')->map(fn ($id) => new MessageId((string) $id))->all();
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
        return $this->db()->table('items')->where('bus', $bus)->where('poster', (string) $agent)
            ->whereIn('type', ['ASK', 'FYI'])->whereNull('finished_at')->where('created_at', '<', now()->subDays(7))
            ->orderBy('created_at')->get()->map(fn ($item) => $this->itemArray($item))->all();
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
    private function itemArray(object $item): array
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
            'created_at' => Carbon::parse($item->created_at)->toIso8601String(),
            'updated_at' => Carbon::parse($item->updated_at)->toIso8601String(),
            'last_event' => (int) $item->last_event,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function eventArray(object $event): array
    {
        return [
            'event' => (int) $event->id,
            'bus' => $event->bus,
            'id' => $event->item_id,
            'type' => $event->type,
            'writer' => $event->writer,
            'addressed_to' => $event->addressed_to,
            'text' => $event->text,
            'created_at' => Carbon::parse($event->created_at)->toIso8601String(),
        ];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('aibus');
    }
}
