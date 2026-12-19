<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Bus\BusException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Extension\Core\Widget\TabsWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\HorizontalAlignment;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use Throwable;

/**
 * `aibus tui`: manage the buses and watch what happens on them. Tabs: Open (the open items, Enter shows a thread),
 * Agents (who watches what, what they hold), History (recent events) and Buses (add, remove, default; Enter shows a
 * bus on its own screen, where its remote is set up). It redraws when
 * the server reports a change; it never polls. The user acts as user@<person>: close, reply, CHECK IN REQUEST.
 */
final class BusScreen
{
    public const array TABS = ['Open', 'Closed', 'Agents', 'History', 'Buses'];

    private const int OPEN = 0;

    private const int CLOSED = 1;

    private const int AGENTS = 2;

    private const int HISTORY = 3;

    private const int BUSES = 4;

    /** The states of an item that is finished (standard v1). */
    private const array FINISHED = ['done', 'cancelled', 'closed', 'merged'];

    public int $tab = 0;

    /** The bus shown, or null for all buses. */
    public ?string $bus = null;

    /** @var array<int, int> the selected row per tab */
    private array $selected = [0, 0, 0, 0, 0];

    /** @var array<string, mixed>|null the item shown with its thread */
    private ?array $detail = null;

    /** How many lines the thread is scrolled down. */
    private int $detailScroll = 0;

    /** The furthest the thread can scroll and the lines one page shows, both from the last draw. */
    private int $detailMaxScroll = 0;

    private int $detailPage = 1;

    /** The bus shown on its own screen (Enter on the Buses tab). */
    private ?BusView $busView = null;

    /** @var array{purpose: string, label: string, text: string, target: mixed}|null */
    private ?array $input = null;

    /** @var array{purpose: string, question: string, target: mixed}|null */
    private ?array $confirm = null;

    /** @var list<array<string, mixed>> */
    private array $buses = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<array<string, mixed>> */
    private array $closed = [];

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
            $this->closed = [];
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
            foreach ($names as $name) {
                foreach ($this->backend->call('message.list', ['bus' => $name, 'all' => true])['items'] as $item) {
                    if (in_array($item['state'], self::FINISHED, true)) {
                        $this->closed[] = $item;
                    }
                }
            }
            usort($this->closed, fn ($a, $b) => $b['updated_at'] <=> $a['updated_at']);
            usort($this->items, fn ($a, $b) => [$this->stateOrder($a['state']), $b['updated_at']] <=> [$this->stateOrder($b['state']), $a['updated_at']]);

            $this->agents = $this->agentRows($status, $held, $waiting, $names);
            $this->history = $this->historyOfDay($this->backend->call('history', array_filter(['bus' => $this->bus, 'limit' => 1000]))['events']);
            $this->syncedAt = now();
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }

        foreach ([self::OPEN => $this->items, self::CLOSED => $this->closed, self::AGENTS => $this->agents, self::HISTORY => $this->history, self::BUSES => $this->buses] as $tab => $rows) {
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
            $this->busView?->load();
            $result = TickResult::Redraw;
        }

        return $result;
    }

    public function handle(object $event): TickResult
    {
        // In raw mode Ctrl+C and Ctrl+D are keys, not signals: they quit. Other Control keys are not the plain letter.
        // The bus screen gets the other Control keys (Ctrl+S saves its form, Ctrl+U clears a field).
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            if (in_array(strtolower($event->char), ['c', 'd'], true)) {
                return TickResult::Quit;
            }
            if ($this->busView === null) {
                return TickResult::Idle;
            }
        }

        $char = $event instanceof CharKeyEvent ? $event->char : null;
        $code = $event instanceof CodedKeyEvent ? $event->code : null;

        if ($this->busView !== null) {
            if ($this->busView->handle($event)) {
                $this->busView = null;
                $this->refresh();
            }
        } elseif ($this->input !== null) {
            $this->handleInput($char, $code);
        } elseif ($this->confirm !== null) {
            $this->handleConfirm($char, $code);
        } elseif ($this->detail !== null) {
            if ($code === KeyCode::Esc || $char === 'q') {
                $this->detail = null;
            } elseif (in_array($code, [KeyCode::Up, KeyCode::Down, KeyCode::PageUp, KeyCode::PageDown, KeyCode::Home, KeyCode::End], true)) {
                $this->scrollDetail($code);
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
        $body = $this->busView?->widget() ?? ($this->detail !== null ? $this->detailWidget() : match ($this->tab) {
            self::OPEN => $this->openWidget(),
            self::CLOSED => $this->closedWidget(),
            self::AGENTS => $this->agentsWidget(),
            self::HISTORY => $this->historyWidget(),
            default => $this->busesWidget(),
        });

        if ($this->confirm !== null) {
            $body = Theme::overlay($body, 'Confirm', $this->confirm['question']."\n\ny: yes   n: no");
        }
        if ($this->input !== null) {
            $body = Theme::overlay($body, $this->input['label'], $this->input['text']."▏\n\nEnter: send   Esc: cancel");
        }

        $synced = $this->syncedAt !== null
            ? 'Last synced '.$this->syncedAt->copy()->setTimezone(date_default_timezone_get())->format('H:i:s')
            : 'Not synced yet';
        $tabBar = TabsWidget::fromTitles(...array_map(Line::fromString(...), self::TABS))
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
        if ($this->busView !== null) {
            return $this->busView->hint();
        }
        if ($this->detail !== null) {
            return 'Esc: back   ↑↓ PgUp PgDn Home End: scroll   c: close   r: reply (FYI)   R: resync';
        }

        return 'Tab: next tab   b: bus   ↑↓: select   R: resync   S: restart server   q: quit   '.match ($this->tab) {
            self::OPEN => 'Enter: thread   c: close   r: reply (FYI)',
            self::CLOSED => 'Enter: thread',
            self::AGENTS => 'k: CHECK IN REQUEST',
            self::HISTORY => '←→: day   p: prune closed',
            default => 'Enter: bus and its remote   a: add   d: remove   s: make default',
        };
    }

    private function handleMain(?string $char, ?KeyCode $code): void
    {
        $rows = match ($this->tab) {
            self::OPEN => $this->items,
            self::CLOSED => $this->closed,
            self::AGENTS => $this->agents,
            self::HISTORY => $this->history,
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
            $char === 'S' => $this->confirm = ['purpose' => 'restart', 'question' => "Restart the aibus server?\nAgents reconnect by themselves; a running `aibus wait` may stop once and needs to be started again.", 'target' => null],
            $this->tab === self::HISTORY && $char === 'p' => $this->askPrune(),
            $this->tab === self::HISTORY && $code === KeyCode::Left => $this->changeDay(1),
            $this->tab === self::HISTORY && $code === KeyCode::Right => $this->changeDay(-1),
            default => null,
        };

        $row = $rows[$this->selected[$this->tab]] ?? null;
        if ($row === null) {
            return;
        }

        if ($this->tab === self::CLOSED && $code === KeyCode::Enter) {
            $this->showDetail($row['bus'], $row['id']);
        } elseif ($this->tab === self::OPEN) {
            if ($code === KeyCode::Enter) {
                $this->showDetail($row['bus'], $row['id']);
            } else {
                $this->handleItemKeys($char, $row);
            }
        } elseif ($this->tab === self::AGENTS && $char === 'k') {
            $this->act('message.post', ['bus' => $row['bus'], 'type' => 'CHECK IN REQUEST', 'to' => $row['agent']], "Asked {$row['agent']} to check in on {$row['bus']}.");
        } elseif ($this->tab === self::BUSES) {
            if ($code === KeyCode::Enter) {
                $this->busView = new BusView($this->backend, $this->status, (string) $row['name']);
            }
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
        if ($char === 'c' && $item['type'] === 'CHECK IN REQUEST') {
            $this->status->set('A CHECK IN REQUEST is not closed: it ends when the agent answers it.', true);
        } elseif ($char === 'c') {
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
            if ($confirm['purpose'] === 'restart') {
                $this->restartServer();
            } elseif ($confirm['purpose'] === 'prune') {
                $this->prune((int) $confirm['target']);
            } elseif ($confirm['purpose'] === 'close') {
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

    /**
     * Shows an item with its thread (what Enter does on Open and Closed).
     */
    public function showItem(string $bus, string $id): void
    {
        $this->showDetail($bus, $id);
    }

    private function showDetail(string $bus, string $id): void
    {
        $this->detailScroll = 0;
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

        return Theme::pane('Open', $this->table(['Bus', 'Id', 'Type', 'State', 'Project', 'From → to', 'Age', 'TLDR'], $rows, self::OPEN, 'Nothing open.',
            [8, 10, 17, 9, 14, 34, 5, 0]));
    }

    private function closedWidget(): Widget
    {
        $rows = array_map(fn (array $item) => [
            $item['bus'], $item['id'], $item['type'], $item['state'], (string) $item['project'],
            $item['poster'].' → '.($item['addressed_to'] ?? 'anyone'),
            $this->age($item['updated_at']), $item['tldr'],
        ], $this->closed);

        return Theme::pane('Closed', $this->table(['Bus', 'Id', 'Type', 'State', 'Project', 'From → to', 'Closed', 'TLDR'], $rows, self::CLOSED, 'Nothing closed yet.',
            [8, 10, 17, 10, 14, 34, 7, 0]));
    }

    private function agentsWidget(): Widget
    {
        $rows = array_map(fn (array $agent) => [
            $agent['agent'], $agent['bus'], $agent['session'] ?? '', $agent['last_seen'], implode(', ', $agent['holds']), implode(', ', $agent['waiting']),
        ], $this->agents);

        return Theme::pane('Agents', $this->table(['Agent', 'Bus', 'Session', 'Last sign of life', 'Holds', 'Waits for it'], $rows, self::AGENTS, 'No agent watches a bus.', [20, 10, 14, 18, 30, 0]));
    }

    private function historyWidget(): Widget
    {
        $rows = array_map(fn (array $event) => [
            Date::parse($event['created_at'])->setTimezone(date_default_timezone_get())->format('m-d H:i'), $event['bus'], $event['type'], $event['writer'],
            (string) $event['id'], strtok($event['text'], "\n") ?: '',
        ], $this->history);

        $day = now()->subDays($this->daysBack)->setTimezone(date_default_timezone_get())->format('l j F');

        return Theme::pane("History · {$day}", $this->table(['When', 'Bus', 'Type', 'Writer', 'Id', 'Line 1'], $rows, self::HISTORY, 'Nothing happened yet.', [12, 10, 17, 26, 10, 0]));
    }

    private function busesWidget(): Widget
    {
        $rows = array_map(fn (array $bus) => [
            $bus['name'],
            $bus['default'] ? 'default' : '',
            $bus['where'] ?? 'local',
            implode(', ', $bus['watching']),
            isset($bus['sync']) ? BusView::syncLine($bus['sync']) : '',
        ], $this->buses);

        return Theme::pane('Buses', $this->table(['Bus', 'Default', 'Where', 'Watching', 'Sync'], $rows, self::BUSES, 'No buses.', [16, 9, 44, 22, 0]));
    }

    /**
     * A thread as a conversation: each message as its own block, with who wrote it and when on top, its text behind a
     * bar in the writer's colour, and an empty line between messages. Replies are indented under the opening message.
     */
    private function detailWidget(): Widget
    {
        $item = $this->detail;

        // Drawn at the pane's width, so a long line is wrapped here and every wrapped line keeps its bar.
        return Theme::pane('Thread', BufferWidget::new(function (BufferContext $context) use ($item): void {
            $width = max(20, $context->area->width);
            $lines = [
                Line::fromSpans(Span::styled("{$item['bus']}/{$item['id']}  {$item['type']}  {$item['state']}".($item['holder'] ? "  · held by {$item['holder']}" : ''), Theme::accent()->addModifier(Modifier::BOLD))),
                Line::fromString(' '),
            ];

            foreach ($item['thread'] as $index => $event) {
                $indent = $index === 0 ? '' : '    ';
                $colour = $this->colourOf($event['writer']);
                $when = Date::parse($event['created_at'])->setTimezone(date_default_timezone_get())->format('Y-m-d H:i');

                $lines[] = Line::fromSpans(
                    Span::fromString($indent),
                    Span::styled($event['writer'], Style::default()->fg($colour)->addModifier(Modifier::BOLD)),
                    Span::styled("  {$when}  #{$event['event']}", Theme::muted()),
                    ...match ($event['remote'] ?? null) {
                        'pending' => [Span::styled('  waiting to be sent', Style::default()->fg(AnsiColor::Yellow))],
                        'refused' => [Span::styled('  refused by the remote: '.implode(' ', $event['remote_problems'] ?? []), Style::default()->fg(AnsiColor::Red))],
                        default => [],
                    },
                );
                foreach ($this->wrap((string) $event['text'], $width - mb_strlen($indent) - 2) as $textLine) {
                    $lines[] = Line::fromSpans(Span::fromString($indent), Span::styled('│ ', Style::default()->fg($colour)), Span::fromString($textLine));
                }
                $lines[] = Line::fromString(' ');
            }

            // Longer than the pane: show one page from the scroll position, with the position on the last line.
            $height = max(1, $context->area->height);
            if (count($lines) > $height) {
                $height = max(1, $height - 1);
                $this->detailMaxScroll = count($lines) - $height;
                $this->detailScroll = min($this->detailScroll, $this->detailMaxScroll);
                $total = count($lines);
                $lines = array_slice($lines, $this->detailScroll, $height);
                $from = $this->detailScroll + 1;
                $to = $this->detailScroll + count($lines);
                $more = $to < $total ? '  ↓ more' : '';
                $lines[] = Line::fromSpans(Span::styled("lines {$from}–{$to} of {$total}{$more}", Theme::muted()));
            } else {
                $this->detailMaxScroll = 0;
                $this->detailScroll = 0;
            }
            $this->detailPage = $height;

            $context->draw(ParagraphWidget::fromLines(...$lines), $context->area);
        }));
    }

    /**
     * Scrolls the thread: a line with ↑↓, a page with PgUp and PgDn, to the top or the end with Home and End.
     */
    private function scrollDetail(KeyCode $code): void
    {
        $page = max(1, $this->detailPage - 1);
        $this->detailScroll = match ($code) {
            KeyCode::Up => $this->detailScroll - 1,
            KeyCode::Down => $this->detailScroll + 1,
            KeyCode::PageUp => $this->detailScroll - $page,
            KeyCode::PageDown => $this->detailScroll + $page,
            KeyCode::Home => 0,
            default => $this->detailMaxScroll,
        };
        $this->detailScroll = max(0, min($this->detailScroll, $this->detailMaxScroll));
    }

    /**
     * Splits text into lines of at most $width characters, on words where it can.
     *
     * @return list<string>
     */
    private function wrap(string $text, int $width): array
    {
        $width = max(10, $width);
        $wrapped = [];
        foreach (explode("\n", $text) as $line) {
            if (mb_strlen($line) <= $width) {
                $wrapped[] = $line;

                continue;
            }
            $current = '';
            foreach (preg_split('/(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $word) {
                while (mb_strlen($word) > $width) {
                    if ($current !== '') {
                        $wrapped[] = rtrim($current);
                        $current = '';
                    }
                    $wrapped[] = mb_substr($word, 0, $width);
                    $word = mb_substr($word, $width);
                }
                if (mb_strlen($current.$word) > $width) {
                    $wrapped[] = rtrim($current);
                    $current = ltrim($word);
                } else {
                    $current .= $word;
                }
            }
            $wrapped[] = rtrim($current);
        }

        return $wrapped;
    }

    /**
     * The same colour for a writer every time; the person (user@) always in white.
     */
    private function colourOf(string $writer): AnsiColor
    {
        if (str_starts_with($writer, 'user@')) {
            return AnsiColor::White;
        }

        $colours = [AnsiColor::Cyan, AnsiColor::Green, AnsiColor::Yellow, AnsiColor::Magenta, AnsiColor::LightBlue, AnsiColor::LightRed];

        return $colours[crc32($writer) % count($colours)];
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
            ->widths(...array_map(fn (int $width, int $column) => $width === 0 ? Constraint::min(10) : Constraint::length($this->fit($header, $rows, $column, $width)), $widths, array_keys($widths)))
            ->select($this->selected[$tab])
            ->highlightStyle(Theme::highlight());
    }

    /**
     * A column's width: as wide as its title and its longest value, so a long bus name or agent id fits, up to 40
     * characters (or the given width, when that is wider).
     *
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    private function fit(array $header, array $rows, int $column, int $guide): int
    {
        $longest = mb_strlen($header[$column] ?? '');
        foreach ($rows as $row) {
            $longest = max($longest, mb_strlen((string) ($row[$column] ?? '')));
        }

        // One more for the space between columns.
        return min($longest, max($guide, 40)) + 1;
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
                'last_seen' => $watcher['last_seen_at'] !== null ? $this->age(Date::parse($watcher['last_seen_at'])->toIso8601String()).' ago' : '',
                'holds' => $held[$watcher['agent']] ?? [],
                'waiting' => $waiting[$watcher['agent']] ?? [],
            ];
        }

        return $rows;
    }

    /**
     * Counts the closed items older than the retention and asks before removing them (like aibus item:prune).
     */
    private function askPrune(): void
    {
        $days = (int) config('aibus.retention_days');

        try {
            $count = (int) $this->backend->call('prune', ['days' => $days, 'dry_run' => true])['count'];
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);

            return;
        }

        if ($count === 0) {
            $this->status->set("Nothing to remove: no closed item is older than {$days} days.");

            return;
        }

        $items = $count === 1 ? '1 closed item' : "{$count} closed items";
        $this->confirm = ['purpose' => 'prune', 'question' => "Remove {$items} finished more than {$days} days ago, with ".($count === 1 ? 'its' : 'their').' messages? This cannot be undone.', 'target' => $days];
    }

    private function prune(int $days): void
    {
        try {
            $count = (int) $this->backend->call('prune', ['days' => $days])['count'];
            $this->status->set('Removed '.($count === 1 ? '1 closed item' : "{$count} closed items").'.');
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }

        $this->refresh();
    }

    private function restartServer(): void
    {
        try {
            $this->backend->restartServer();
            $this->status->set('Restarted the aibus server.');
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }

        $this->refresh();
    }

    /**
     * Loads everything from the server again now (the screen also does this on every event the server sends).
     */
    private function resync(): void
    {
        $before = $this->syncedAt;
        try {
            $this->backend->call('bus.sync');
        } catch (Throwable) {
            // The screen shows the remotes' errors on the Buses tab.
        }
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
        $this->selected[self::HISTORY] = 0;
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

        return array_values(array_filter($events, fn (array $event) => Date::parse($event['created_at'])->setTimezone($zone)->format('Y-m-d') === $day));
    }

    private function stateOrder(string $state): int
    {
        return ['claimed' => 0, 'open' => 1, 'answered' => 2][$state] ?? 3;
    }

    private function age(string $time): string
    {
        $minutes = (int) Date::parse($time)->diffInMinutes(now(), true);

        return match (true) {
            $minutes < 60 => "{$minutes}m",
            $minutes < 1440 => intdiv($minutes, 60).'h',
            default => intdiv($minutes, 1440).'d',
        };
    }
}
