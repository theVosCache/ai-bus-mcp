<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Bus\BusException;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\Bar;
use TheVosCache\McpSuite\Tui\StatusMessage;
use Throwable;

/**
 * What the tabs of `aibus tui` show, loaded from the service: the buses, the open and closed items, the agents and
 * the history of one day, for the bus shown (or all of them). It loads everything again on every event the service
 * pushes; it never polls. Every change the screen makes goes through act(), which says how it went in the status
 * line.
 */
final class BusData
{
    /** The states of an item that is finished (the message standard). */
    private const array FINISHED = ['done', 'cancelled', 'closed', 'merged'];

    /** The types that open a thread, as the type bar has them. */
    public const array TYPES = ['TASK', 'PR', 'ASK', 'FYI', 'CHECK IN REQUEST'];

    /** The bus shown, or null for all buses. */
    public ?string $bus = null;

    /** The type of item Open and Closed show, or null for all types. */
    public ?string $type = null;

    /** The day the History tab shows: 0 is today, 1 yesterday, and so on. */
    public int $daysBack = 0;

    /** The zone of the service: it decides what a day is, also when this terminal has another one. */
    private ?DateTimeZone $zone = null;

    /** @var list<array<string, mixed>> */
    public array $buses = [];

    /** @var list<array<string, mixed>> */
    public array $items = [];

    /** @var list<array<string, mixed>> */
    public array $closed = [];

    /** @var list<array<string, mixed>> */
    public array $agents = [];

    /** @var list<array<string, mixed>> */
    public array $history = [];

    /** When everything was last loaded from the service; null until that worked once. */
    public ?Carbon $syncedAt = null;

    /** Raised every time something was loaded again, so a tab knows to redraw (and an open view loads again). */
    public int $version = 0;

    public function __construct(public readonly Backend $backend, public readonly StatusMessage $message = new StatusMessage)
    {
        $this->refresh();
    }

    /**
     * Reads the events the service pushed; when there were any, everything is loaded again.
     *
     * @return bool whether something was loaded again
     */
    public function tick(): bool
    {
        if ($this->backend->events() === []) {
            return false;
        }
        $this->refresh();

        return true;
    }

    /**
     * Load everything again from the service.
     */
    public function refresh(): void
    {
        try {
            $status = $this->backend->call('status');
            $this->buses = array_values($status['buses']);
            $this->zone = isset($status['timezone']) ? new DateTimeZone((string) $status['timezone']) : null;
            if ($this->bus !== null && ! in_array($this->bus, array_column($this->buses, 'name'), true)) {
                $this->bus = null;
            }

            $names = $this->bus === null ? array_column($this->buses, 'name') : [$this->bus];
            $items = [];
            $closed = [];
            $held = [];
            $waiting = [];
            foreach ($names as $name) {
                foreach ($this->backend->call('message.list', ['bus' => $name])['items'] as $item) {
                    $items[] = $item;
                    if ($item['holder'] !== null) {
                        $held[$item['holder']][] = "{$name}/{$item['id']}";
                    }
                    foreach ($item['places'] ?? [] as $reviewer) {
                        $held[$reviewer][] = "{$name}/{$item['id']}";
                    }
                    if ($item['addressed_to'] !== null && $item['state'] === 'open' && $item['type'] !== 'CHECK IN REQUEST') {
                        $waiting[$item['addressed_to']][] = "{$name}/{$item['id']}";
                    }
                }
            }
            foreach ($names as $name) {
                foreach ($this->backend->call('message.list', ['bus' => $name, 'all' => true])['items'] as $item) {
                    if (self::isFinished($item)) {
                        $closed[] = $item;
                    }
                }
            }
            usort($closed, fn ($a, $b) => $b['updated_at'] <=> $a['updated_at']);
            usort($items, fn ($a, $b) => [$this->stateOrder($a['state']), $b['updated_at']] <=> [$this->stateOrder($b['state']), $a['updated_at']]);

            $this->items = $items;
            $this->closed = $closed;
            $this->agents = $this->agentRows($status, $held, $waiting, $names);
            $this->history = $this->backend->call('history', array_filter(['bus' => $this->bus, 'day' => $this->day()->format('Y-m-d')]))['events'];
            $this->syncedAt = now();
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);
        }
        $this->version++;
    }

    /**
     * A change through the service; its refusal, also one by the remote, goes to the status line. Everything is loaded again after it.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null null after a refusal
     */
    public function act(string $method, array $params, string $done): ?array
    {
        try {
            $answer = $this->backend->call($method, $params);
            $remote = (array) ($answer['remote'] ?? []);
            // On a remote bus the remote decides, or it has not heard of it yet.
            match ($remote['state'] ?? null) {
                'refused' => $this->message->set('The remote refused it, so it does not count: '.implode(' ', (array) ($remote['problems'] ?? [])), true),
                'queued' => $this->message->set($done.' '.($remote['note'] ?? 'Not sent yet.')),
                default => $this->message->set($done),
            };
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);
            $answer = null;
        }
        $this->refresh();

        return $answer;
    }

    /**
     * One item with its thread, or null (the status line says why).
     *
     * @return array<string, mixed>|null
     */
    public function item(string $bus, string $id): ?array
    {
        try {
            return $this->backend->call('message.get', ['bus' => $bus, 'id' => $id]);
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);

            return null;
        }
    }

    /**
     * All buses → each bus → all buses; with -1 the other way round.
     */
    public function nextBus(int $step = 1): void
    {
        $this->bus = self::next([null, ...array_column($this->buses, 'name')], $this->bus, $step);
        $this->refresh();
    }

    /**
     * All types → each type → all types; with -1 the other way round.
     */
    public function nextType(int $step = 1): void
    {
        $this->type = self::next([null, ...self::TYPES], $this->type, $step);
    }

    /**
     * The items of the chosen type.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function ofType(array $items): array
    {
        return $this->type === null ? $items : array_values(array_filter($items, fn (array $item): bool => $item['type'] === $this->type));
    }

    /**
     * All buses and each bus with its number of open items (without it from a server that does not say it yet).
     */
    public function busBar(): Bar
    {
        $names = array_column($this->buses, 'name');
        $open = array_column($this->buses, 'open', 'name');
        $label = fn (string $name, ?int $count): string => $count === null ? $name : "{$name} ({$count})";

        return new Bar('Bus', [
            $label('All buses', count($open) === count($names) ? (int) array_sum($open) : null),
            ...array_map(fn (string $name): string => $label($name, $open[$name] ?? null), $names),
        ], (int) array_search($this->bus, [null, ...$names], true));
    }

    /**
     * All types and each type, with how many of these items there are of it.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function typeBar(array $items): Bar
    {
        $counts = array_count_values(array_column($items, 'type'));

        return new Bar('Type', [
            'All '.count($items),
            ...array_map(fn (string $type): string => $type.' '.($counts[$type] ?? 0), self::TYPES),
        ], (int) array_search($this->type, [null, ...self::TYPES], true));
    }

    /**
     * Syncs the remotes and loads everything again now (the screen also does this on every event the service sends).
     */
    public function resync(): void
    {
        $before = $this->syncedAt;
        try {
            $this->backend->call('bus.sync');
        } catch (Throwable) {
            // The screen shows the remotes' errors on the Buses tab.
        }
        $this->refresh();
        if ($this->syncedAt !== $before) {
            $this->message->set('Synced with the server.');
        }
    }

    public function restartServer(): void
    {
        try {
            $this->backend->restartServer();
            $this->message->set('Restarted the aibus server.');
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);
        }
        $this->refresh();
    }

    /**
     * The day the History tab shows, in the zone of the service.
     */
    public function day(): Carbon
    {
        return $this->inZone(now())->subDays($this->daysBack);
    }

    /**
     * A time in the zone of the service, as the History tab shows it.
     */
    public function inZone(Carbon $time): Carbon
    {
        return $time->copy()->setTimezone($this->zone ?? LocalTime::zone());
    }

    public function changeDay(int $step): void
    {
        $this->daysBack = max(0, $this->daysBack + $step);
        $this->refresh();
    }

    /**
     * How many closed items are older than the days; null after a refusal.
     */
    public function prunable(int $days): ?int
    {
        try {
            return (int) $this->backend->call('prune', ['days' => $days, 'dry_run' => true])['count'];
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);

            return null;
        }
    }

    public function prune(int $days): void
    {
        try {
            $count = (int) $this->backend->call('prune', ['days' => $days])['count'];
            $this->message->set('Removed '.($count === 1 ? '1 closed item' : "{$count} closed items").'.');
        } catch (BusException|RuntimeException $exception) {
            $this->message->set($exception->getMessage(), true);
        }
        $this->refresh();
    }

    /**
     * The screen's title: aibus and the bus shown.
     */
    public function title(): string
    {
        return 'aibus · '.($this->bus ?? 'all buses');
    }

    /**
     * Right of the tab bar: when it last synced with the service.
     */
    public function syncLine(): string
    {
        return ($this->syncedAt !== null
            ? 'Last synced '.LocalTime::format($this->syncedAt)
            : 'Not synced yet').' · R: resync';
    }

    /**
     * The state of an item; for a PR with review places also how many are taken, such as `open 1/2`.
     *
     * @param  array<string, mixed>  $item
     */
    public static function state(array $item): string
    {
        return $item['state'].(isset($item['reviewers']) ? ' '.count($item['places'])."/{$item['reviewers']}" : '');
    }

    /**
     * The version of the message standard a bus is on.
     */
    public function standard(string $bus): int
    {
        return (int) (array_column($this->buses, 'standard', 'name')[$bus] ?? 1);
    }

    public static function age(string $time): string
    {
        $minutes = (int) Date::parse($time)->diffInMinutes(now(), true);

        return match (true) {
            $minutes < 60 => "{$minutes}m",
            $minutes < 1440 => intdiv($minutes, 60).'h',
            default => intdiv($minutes, 1440).'d',
        };
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array<string, list<string>>  $held
     * @param  array<string, list<string>>  $waiting
     * @param  list<string>  $buses
     * @return list<array<string, mixed>>
     */
    private function agentRows(array $status, array $held, array $waiting, array $buses): array
    {
        $sessions = [];
        foreach ($status['sessions'] as $session) {
            foreach ($session['watching'] as $bus) {
                $sessions["{$session['agent']}|{$bus}"] = $session['id'];
            }
        }

        $rows = [];
        foreach ($status['watchers'] as $watcher) {
            if (! in_array($watcher['bus'], $buses, true)) {
                continue;
            }
            $rows[] = [
                'agent' => $watcher['agent'],
                'bus' => $watcher['bus'],
                'session' => $sessions["{$watcher['agent']}|{$watcher['bus']}"] ?? null,
                'last_seen' => $watcher['last_seen_at'] !== null ? self::age(Date::parse($watcher['last_seen_at'])->toIso8601String()).' ago' : '',
                'holds' => $held[$watcher['agent']] ?? [],
                'waiting' => $waiting[$watcher['agent']] ?? [],
            ];
        }

        return $rows;
    }

    /**
     * Whether nothing is left to do about an item. An answered CHECK IN REQUEST is over; an answered ASK still waits for its
     * poster.
     *
     * @param  array<string, mixed>  $item
     */
    private static function isFinished(array $item): bool
    {
        return in_array($item['state'], self::FINISHED, true) || ($item['type'] === 'CHECK IN REQUEST' && $item['state'] === 'answered');
    }

    /**
     * @param  non-empty-list<string|null>  $choices
     */
    private static function next(array $choices, ?string $current, int $step): ?string
    {
        $count = count($choices);

        return $choices[((int) array_search($current, $choices, true) + $step + $count) % $count];
    }

    private function stateOrder(string $state): int
    {
        return ['claimed' => 0, 'open' => 1, 'answered' => 2][$state] ?? 3;
    }
}
