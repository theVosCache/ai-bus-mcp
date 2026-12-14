<?php

declare(strict_types=1);

namespace App\Tui;

use App\Bus\BusException;
use Illuminate\Support\Carbon;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Extension\Core\Widget\TabsWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\HorizontalAlignment;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;

/**
 * `aibus tui`: manage the buses and watch what happens on them. Tabs: Open (the open items, Enter shows a thread),
 * Agents (who watches what, what they hold), History (recent events) and Buses (add, remove, default). It redraws when
 * the server reports a change; it never polls. The user acts as user@<person>: close, reply, CHECK IN REQUEST.
 */
final class BusScreen
{
    public const TABS = ['Open', 'Agents', 'History', 'Buses'];

    public int $tab = 0;

    /** The bus shown, or null for all buses. */
    public ?string $bus = null;

    /** @var array<int, int> the selected row per tab */
    private array $selected = [0, 0, 0, 0];

    /** @var array<string, mixed>|null the item shown with its thread */
    private ?array $detail = null;

    /** @var array{purpose: string, label: string, text: string, target: mixed}|null */
    private ?array $input = null;

    /** @var array{purpose: string, question: string, target: mixed}|null */
    private ?array $confirm = null;

    /** @var list<array<string, mixed>> */
    private array $buses = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<array<string, mixed>> */
    private array $agents = [];

    /** @var list<array<string, mixed>> */
    private array $history = [];

    /** The day the History tab shows: 0 is today, 1 yesterday, and so on. */
    public int $daysBack = 0;

    private bool $quit = false;

    /** When the screen last loaded everything from the server; null until that worked once. */
    private ?Carbon $syncedAt = null;

    public function __construct(private readonly Backend $backend, private readonly StatusMessage $status = new StatusMessage)
    {
        $this->refresh();
    }

    public function status(): StatusMessage
    {
        return $this->status;
    }

    /**
     * Load everything again from the server.
     */
    public function refresh(): void
    {
        try {
            $status = $this->backend->call('status');
            $this->buses = $status['buses'];
            if ($this->bus !== null && ! in_array($this->bus, array_column($this->buses, 'name'), true)) {
                $this->bus = null;
            }

            $names = $this->bus === null ? array_column($this->buses, 'name') : [$this->bus];
            $this->items = [];
            $held = [];
            $waiting = [];
            foreach ($names as $name) {
                foreach ($this->backend->call('message.list', ['bus' => $name])['items'] as $item) {
                    $this->items[] = $item;
                    if ($item['holder'] !== null) {
                        $held[$item['holder']][] = "{$name}/{$item['id']}";
                    }
                    if ($item['addressed_to'] !== null && $item['state'] === 'open' && $item['type'] !== 'CHECK IN REQUEST') {
                        $waiting[$item['addressed_to']][] = "{$name}/{$item['id']}";
                    }
                }
            }
            usort($this->items, fn ($a, $b) => [$this->stateOrder($a['state']), $b['updated_at']] <=> [$this->stateOrder($b['state']), $a['updated_at']]);

            $this->agents = $this->agentRows($status, $held, $waiting, $names);
            $this->history = $this->historyOfDay($this->backend->call('history', array_filter(['bus' => $this->bus, 'limit' => 1000]))['events']);
            $this->syncedAt = now();
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }

        foreach ([0 => $this->items, 1 => $this->agents, 2 => $this->history, 3 => $this->buses] as $tab => $rows) {
            $this->selected[$tab] = max(0, min($this->selected[$tab], count($rows) - 1));
        }
    }

    public function tick(): TickResult
    {
        if ($this->quit) {
            return TickResult::Quit;
        }

        $result = $this->status->clearExpired() ? TickResult::Redraw : TickResult::Idle;

        if ($this->backend->events() !== []) {
            $this->refresh();
            if ($this->detail !== null) {
                $this->showDetail($this->detail['bus'], $this->detail['id']);
            }
            $result = TickResult::Redraw;
        }

        return $result;
    }

    public function handle(object $event): TickResult
    {
        $char = $event instanceof CharKeyEvent ? $event->char : null;
        $code = $event instanceof CodedKeyEvent ? $event->code : null;

        if ($this->input !== null) {
            $this->handleInput($char, $code);
        } elseif ($this->confirm !== null) {
            $this->handleConfirm($char, $code);
        } elseif ($this->detail !== null) {
            if ($code === KeyCode::Esc || $char === 'q') {
                $this->detail = null;
            } elseif ($char === 'R') {
                $this->resync();
            } else {
                $this->handleItemKeys($char, $this->detail);
            }
        } else {
            $this->handleMain($char, $code);
        }

        return $this->quit ? TickResult::Quit : TickResult::Redraw;
    }

    public function build(): Widget
    {
        $body = $this->detail !== null ? $this->detailWidget() : match ($this->tab) {
            0 => $this->openWidget(),
            1 => $this->agentsWidget(),
            2 => $this->historyWidget(),
            default => $this->busesWidget(),
        };

        if ($this->confirm !== null) {
            $body = Theme::overlay($body, 'Confirm', $this->confirm['question']."\n\ny: yes   n: no");
        }
        if ($this->input !== null) {
            $body = Theme::overlay($body, $this->input['label'], $this->input['text']."▏\n\nEnter: send   Esc: cancel");
        }

        $synced = $this->syncedAt !== null
            ? 'Last synced '.$this->syncedAt->copy()->setTimezone(date_default_timezone_get())->format('H:i:s')
            : 'Not synced yet';
        $tabBar = TabsWidget::fromTitles(...array_map(fn (string $title) => Line::fromString($title), self::TABS))
            ->select($this->tab)->highlightStyle(Theme::highlight());
        $syncState = ParagraphWidget::fromString($synced.' · R: resync')->alignment(HorizontalAlignment::Right)->style(Theme::muted());
        $tabs = Theme::pane('aibus · '.($this->bus ?? 'all buses'), GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::min(30), Constraint::length(mb_strlen($synced) + 13))
            ->widgets($tabBar, $syncState));

        $message = $this->status->text();
        $status = $message !== null
            ? Theme::text($message, $this->status->isError() ? Theme::danger() : Theme::notice())
            : Theme::text($this->hint(), Theme::muted());

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(3), Constraint::min(5), Constraint::length(3))
            ->widgets($tabs, $body, Theme::pane('Keys', $status));
    }

    public function hint(): string
    {
        if ($this->detail !== null) {
            return 'Esc: back   c: close   r: reply (FYI)   R: resync';
        }

        return 'Tab: next tab   b: bus   ↑↓: select   R: resync   q: quit   '.match ($this->tab) {
            0 => 'Enter: thread   c: close   r: reply (FYI)',
            1 => 'k: CHECK IN REQUEST',
            2 => '←→: day',
            default => 'a: add   d: remove   s: make default',
        };
    }

    private function handleMain(?string $char, ?KeyCode $code): void
    {
        $rows = match ($this->tab) {
            0 => $this->items,
            1 => $this->agents,
            2 => $this->history,
            default => $this->buses,
        };

        match (true) {
            $code === KeyCode::Tab => $this->tab = ($this->tab + 1) % count(self::TABS),
            $code === KeyCode::BackTab => $this->tab = ($this->tab + count(self::TABS) - 1) % count(self::TABS),
            $code === KeyCode::Down => $this->selected[$this->tab] = min(count($rows) - 1, $this->selected[$this->tab] + 1),
            $code === KeyCode::Up => $this->selected[$this->tab] = max(0, $this->selected[$this->tab] - 1),
            $char === 'q' => $this->quit = true,
            $char === 'b' => $this->nextBus(),
            $char === 'R' => $this->resync(),
            $this->tab === 2 && $code === KeyCode::Left => $this->changeDay(1),
            $this->tab === 2 && $code === KeyCode::Right => $this->changeDay(-1),
            default => null,
        };

        $row = $rows[$this->selected[$this->tab]] ?? null;
        if ($row === null) {
            return;
        }

        if ($this->tab === 0) {
            if ($code === KeyCode::Enter) {
                $this->showDetail($row['bus'], $row['id']);
            } else {
                $this->handleItemKeys($char, $row);
            }
        } elseif ($this->tab === 1 && $char === 'k') {
            $this->act('message.post', ['bus' => $row['bus'], 'type' => 'CHECK IN REQUEST', 'to' => $row['agent']], "Asked {$row['agent']} to check in on {$row['bus']}.");
        } elseif ($this->tab === 3) {
            match ($char) {
                'a' => $this->input = ['purpose' => 'addBus', 'label' => 'New bus name', 'text' => '', 'target' => null],
                'd' => $this->confirm = ['purpose' => 'removeBus', 'question' => "Remove bus '{$row['name']}' with everything on it?", 'target' => $row['name']],
                's' => $this->act('bus.default', ['name' => $row['name']], "'{$row['name']}' is now the default bus."),
                default => null,
            };
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function handleItemKeys(?string $char, array $item): void
    {
        if ($char === 'c') {
            $this->confirm = ['purpose' => 'close', 'question' => "Close {$item['bus']}/{$item['id']} ({$item['tldr']})?", 'target' => $item];
        } elseif ($char === 'r') {
            $this->input = ['purpose' => 'reply', 'label' => "FYI reply to {$item['id']}: TLDR", 'text' => '', 'target' => $item];
        }
    }

    private function handleInput(?string $char, ?KeyCode $code): void
    {
        if ($code === KeyCode::Esc) {
            $this->input = null;

            return;
        }
        if ($code === KeyCode::Backspace) {
            $this->input['text'] = mb_substr($this->input['text'], 0, -1);

            return;
        }
        if ($code !== KeyCode::Enter) {
            if ($char !== null) {
                $this->input['text'] .= $char;
            }

            return;
        }

        $input = $this->input;
        $this->input = null;
        $text = trim($input['text']);

        if ($input['purpose'] === 'addBus') {
            $this->act('bus.add', ['name' => $text], "Added bus '{$text}'.");
        } else {
            $item = $input['target'];
            $this->act('message.reply', ['bus' => $item['bus'], 'id' => $item['id'], 'type' => 'FYI', 'project' => $item['project'], 'tldr' => $text], "Replied to {$item['id']}.");
        }
    }

    private function handleConfirm(?string $char, ?KeyCode $code): void
    {
        $confirm = $this->confirm;
        if ($char === 'y') {
            $this->confirm = null;
            if ($confirm['purpose'] === 'close') {
                $item = $confirm['target'];
                $this->act('message.close', ['bus' => $item['bus'], 'id' => $item['id'], 'tldr' => 'Closed by the user'], "Closed {$item['id']}.");
            } else {
                $this->act('bus.remove', ['name' => $confirm['target']], "Removed bus '{$confirm['target']}'.");
            }
        } elseif ($char === 'n' || $code === KeyCode::Esc) {
            $this->confirm = null;
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function act(string $method, array $params, string $done): void
    {
        try {
            $this->backend->call($method, $params);
            $this->status->set($done);
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }

        $this->refresh();
        if ($this->detail !== null) {
            $this->showDetail($this->detail['bus'], $this->detail['id']);
        }
    }

    private function showDetail(string $bus, string $id): void
    {
        try {
            $this->detail = $this->backend->call('message.get', ['bus' => $bus, 'id' => $id]);
        } catch (BusException|RuntimeException $exception) {
            $this->detail = null;
            $this->status->set($exception->getMessage(), true);
        }
    }

    private function nextBus(): void
    {
        $names = [null, ...array_column($this->buses, 'name')];
        $index = array_search($this->bus, $names, true);
        $this->bus = $names[((int) $index + 1) % count($names)];
        $this->refresh();
    }

    private function openWidget(): Widget
    {
        $rows = array_map(fn (array $item) => [
            $item['bus'], $item['id'], $item['type'], $item['state'], (string) $item['project'],
            $item['poster'].' → '.($item['addressed_to'] ?? 'anyone'),
            $this->age($item['created_at']), $item['tldr'],
        ], $this->items);

        return Theme::pane('Open', $this->table(['Bus', 'Id', 'Type', 'State', 'Project', 'From → to', 'Age', 'TLDR'], $rows, 0, 'Nothing open.',
            [8, 10, 17, 9, 14, 34, 5, 0]));
    }

    private function agentsWidget(): Widget
    {
        $rows = array_map(fn (array $agent) => [
            $agent['agent'], $agent['bus'], $agent['session'] ?? '', $agent['last_seen'], implode(', ', $agent['holds']), implode(', ', $agent['waiting']),
        ], $this->agents);

        return Theme::pane('Agents', $this->table(['Agent', 'Bus', 'Session', 'Last sign of life', 'Holds', 'Waits for it'], $rows, 1, 'No agent watches a bus.', [20, 10, 14, 18, 30, 0]));
    }

    private function historyWidget(): Widget
    {
        $rows = array_map(fn (array $event) => [
            Carbon::parse($event['created_at'])->setTimezone(date_default_timezone_get())->format('m-d H:i'), $event['bus'], $event['type'], $event['writer'],
            (string) $event['id'], strtok($event['text'], "\n") ?: '',
        ], $this->history);

        $day = now()->subDays($this->daysBack)->setTimezone(date_default_timezone_get())->format('l j F');

        return Theme::pane("History · {$day}", $this->table(['When', 'Bus', 'Type', 'Writer', 'Id', 'Line 1'], $rows, 2, 'Nothing happened yet.', [12, 10, 17, 26, 10, 0]));
    }

    private function busesWidget(): Widget
    {
        $rows = array_map(fn (array $bus) => [
            $bus['name'], $bus['default'] ? 'default' : '', $bus['kind'], implode(', ', $bus['watching']),
        ], $this->buses);

        return Theme::pane('Buses', $this->table(['Bus', 'Default', 'Kind', 'Watching'], $rows, 3, 'No buses.', [16, 9, 8, 0]));
    }

    private function detailWidget(): Widget
    {
        $item = $this->detail;
        $lines = ["{$item['bus']}/{$item['id']}  {$item['type']}  {$item['state']}".($item['holder'] ? "  held by {$item['holder']}" : ''), ''];
        foreach ($item['thread'] as $event) {
            $lines[] = '— #'.$event['event'].'  '.Carbon::parse($event['created_at'])->setTimezone(date_default_timezone_get())->format('Y-m-d H:i');
            $lines[] = $event['text'];
            $lines[] = '';
        }

        return Theme::pane('Thread', Theme::text(implode("\n", $lines)));
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     * @param  list<int>  $widths  0 means: the rest
     */
    private function table(array $header, array $rows, int $tab, string $empty, array $widths): Widget
    {
        if ($rows === []) {
            return Theme::text($empty, Theme::muted());
        }

        return TableWidget::default()
            ->header(TableRow::fromCells(...array_map(fn (string $title) => TableCell::fromLine(Line::fromString($title)), $header)))
            ->rows(...array_map(fn (array $row) => TableRow::fromStrings(...$row), $rows))
            ->widths(...array_map(fn (int $width) => $width === 0 ? Constraint::min(10) : Constraint::length($width), $widths))
            ->select($this->selected[$tab])
            ->highlightStyle(Theme::highlight());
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
                'last_seen' => $watcher['last_seen_at'] !== null ? $this->age(Carbon::parse($watcher['last_seen_at'])->toIso8601String()).' ago' : '',
                'holds' => $held[$watcher['agent']] ?? [],
                'waiting' => $waiting[$watcher['agent']] ?? [],
            ];
        }

        return $rows;
    }

    /**
     * Loads everything from the server again now (the screen also does this on every event the server sends).
     */
    private function resync(): void
    {
        $before = $this->syncedAt;
        $this->refresh();
        if ($this->detail !== null) {
            $this->showDetail($this->detail['bus'], $this->detail['id']);
        }
        if ($this->syncedAt !== $before) {
            $this->status->set('Synced with the server.');
        }
    }

    private function changeDay(int $step): void
    {
        $this->daysBack = max(0, $this->daysBack + $step);
        $this->selected[2] = 0;
        $this->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function historyOfDay(array $events): array
    {
        $zone = date_default_timezone_get();
        $day = now()->setTimezone($zone)->subDays($this->daysBack)->format('Y-m-d');

        return array_values(array_filter($events, fn (array $event) => Carbon::parse($event['created_at'])->setTimezone($zone)->format('Y-m-d') === $day));
    }

    private function stateOrder(string $state): int
    {
        return ['claimed' => 0, 'open' => 1, 'answered' => 2][$state] ?? 3;
    }

    private function age(string $time): string
    {
        $minutes = (int) Carbon::parse($time)->diffInMinutes(now(), true);

        return match (true) {
            $minutes < 60 => "{$minutes}m",
            $minutes < 1440 => intdiv($minutes, 60).'h',
            default => intdiv($minutes, 1440).'d',
        };
    }
}
