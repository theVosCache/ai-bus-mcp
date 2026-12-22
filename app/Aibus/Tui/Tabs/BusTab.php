<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use App\Aibus\Tui\BusData;
use App\Aibus\Tui\BusView;
use App\Aibus\Tui\ThreadView;
use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\TakesEscape;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * What every tab of `aibus tui` shares: a table of rows to select, the keys of every tab (b: next bus, R: resync,
 * S: restart the server, q, Ctrl+C or Ctrl+D: quit), a view inside the tab (a thread, a bus) that Esc closes, a
 * yes/no question and a one-line input. The tab itself gives its rows, its table and its own keys.
 */
abstract class BusTab implements Tab, TakesEscape
{
    protected int $selected = 0;

    protected ?ThreadView $thread = null;

    protected ?BusView $busView = null;

    /** @var array{purpose: string, label: string, text: string, target: mixed}|null */
    private ?array $input = null;

    /** @var array{purpose: string, question: string, target: mixed}|null */
    private ?array $confirm = null;

    private int $seen = -1;

    /**
     * @param  Closure(): void  $quit  ends the screen
     */
    public function __construct(protected readonly BusData $data, private readonly Closure $quit)
    {
        // What the tab shows now is drawn anyway; a tick redraws only when the service reported a change since.
        $this->seen = $data->version;
    }

    /**
     * @return list<array<string, mixed>>
     */
    abstract protected function rows(): array;

    abstract protected function body(): Widget;

    /** The keys of this tab, after the shared ones, for the status line. */
    abstract protected function keys(): string;

    /**
     * A key of this tab on its list (the selected row, or null when the list is empty).
     *
     * @param  array<string, mixed>|null  $row
     */
    protected function key(?string $char, ?KeyCode $code, ?array $row): void {}

    /**
     * A key while a thread is shown (besides Esc, the scroll keys and R).
     */
    protected function threadKey(?string $char): void {}

    /**
     * A yes to a question this tab asked.
     */
    protected function confirmed(string $purpose, mixed $target): void {}

    /**
     * What was typed into an input this tab asked for.
     */
    protected function entered(string $purpose, string $text, mixed $target): void {}

    public function handle(object $event): void
    {
        // In raw mode Ctrl+C and Ctrl+D are keys, not signals: they quit. Other Control keys are not the plain letter;
        // the bus view gets them (Ctrl+S saves its form, Ctrl+U clears a field).
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            if (in_array(strtolower($event->char), ['c', 'd'], true)) {
                ($this->quit)();

                return;
            }
            if (! $this->busView instanceof BusView) {
                return;
            }
        }

        $char = $event instanceof CharKeyEvent ? $event->char : null;
        $code = $event instanceof CodedKeyEvent ? $event->code : null;

        if ($this->busView instanceof BusView) {
            if ($this->busView->handle($event)) {
                $this->busView = null;
                $this->data->refresh();
            }
        } elseif ($this->input !== null) {
            $this->input = $this->handleInput($this->input, $char, $code);
        } elseif ($this->confirm !== null) {
            $this->handleConfirm($this->confirm, $char, $code);
        } elseif ($this->thread instanceof ThreadView) {
            if ($code === KeyCode::Esc || $char === 'q') {
                $this->thread = null;
            } elseif ($this->thread->scroll($event)) {
                // Scrolled.
            } elseif ($char === 'R') {
                $this->data->resync();
                $this->reloadThread();
            } else {
                $this->threadKey($char);
            }
        } else {
            $this->handleList($char, $code);
        }
    }

    public function build(): Widget
    {
        $this->selected = max(0, min($this->selected, count($this->rows()) - 1));
        $body = $this->busView?->widget() ?? $this->thread?->widget() ?? $this->body();

        if ($this->confirm !== null) {
            $body = Theme::overlay($body, 'Confirm', $this->confirm['question']."\n\ny: yes   n: no");
        }
        if ($this->input !== null) {
            $body = Theme::overlay($body, $this->input['label'], $this->input['text']."▏\n\nEnter: send   Esc: cancel");
        }

        return $body;
    }

    public function isEditing(): bool
    {
        return $this->input !== null || $this->confirm !== null || ($this->busView?->isEditing() ?? false);
    }

    public function takesEscape(): bool
    {
        return $this->isEditing() || $this->thread instanceof ThreadView || $this->busView instanceof BusView;
    }

    public function hint(): string
    {
        if ($this->busView instanceof BusView) {
            return $this->busView->hint();
        }
        if ($this->thread instanceof ThreadView) {
            return 'Esc: back   ↑↓ PgUp PgDn Home End: scroll   c: close   m: merged   r: reply (FYI)   R: resync';
        }

        return 'Tab: next tab   b: bus   ↑↓: select   R: resync   S: restart server   q: quit   '.$this->keys();
    }

    public function tick(): TickResult
    {
        $this->data->tick();
        if ($this->seen === $this->data->version) {
            return TickResult::Idle;
        }
        $this->seen = $this->data->version;
        $this->reloadThread();
        $this->busView?->load();

        return TickResult::Redraw;
    }

    /**
     * Shows an item with its thread inside this tab.
     */
    public function showItem(string $bus, string $id): void
    {
        $item = $this->data->item($bus, $id);
        $this->thread = $item !== null ? new ThreadView($item) : null;
    }

    /**
     * A yes/no question; a yes goes to confirmed() with its purpose and what it is about.
     */
    protected function ask(string $purpose, string $question, mixed $target = null): void
    {
        $this->confirm = ['purpose' => $purpose, 'question' => $question, 'target' => $target];
    }

    protected function prompt(string $purpose, string $label, mixed $target = null): void
    {
        $this->input = ['purpose' => $purpose, 'label' => $label, 'text' => '', 'target' => $target];
    }

    /**
     * A change through the service (the status line says how it went); an open thread loads again.
     *
     * @param  array<string, mixed>  $params
     */
    protected function act(string $method, array $params, string $done): void
    {
        $this->data->act($method, $params, $done);
        $this->reloadThread();
    }

    /**
     * Close, mark as merged and reply, on an item in the list or the one shown.
     *
     * @param  array<string, mixed>  $item
     */
    protected function itemKeys(?string $char, array $item): void
    {
        if ($char === 'c' && $item['type'] === 'CHECK IN REQUEST') {
            $this->data->message->set('A CHECK IN REQUEST is not closed: it ends when the agent answers it.', true);
        } elseif ($char === 'c' && $item['type'] === 'ASK' && $item['state'] === 'open' && $this->data->standard((string) $item['bus']) > 1) {
            $this->prompt('closeAsk', "Close {$item['id']}, which nobody answered: the reason, or the answer you found", $item);
        } elseif ($char === 'm') {
            $this->askMerged($item);
        } elseif ($char === 'c') {
            $this->ask('close', "Close {$item['bus']}/{$item['id']} ({$item['tldr']})?", $item);
        } elseif ($char === 'r') {
            $this->prompt('reply', "FYI reply to {$item['id']}: TLDR", $item);
        }
    }

    /**
     * Merging happens on the code host; this only says so on the bus. Anyone may read a PR, only its own side ends it.
     *
     * @param  array<string, mixed>  $item
     */
    private function askMerged(array $item): void
    {
        if ($item['type'] !== 'PR') {
            $this->data->message->set('Only a PR is merged.', true);
        } elseif (! str_ends_with((string) $item['poster'], '@'.config('aibus.person'))) {
            $this->data->message->set("Only a PR of your own agents is marked as merged here; this one is from {$item['poster']}.", true);
        } else {
            $this->ask('merge', "Mark {$item['bus']}/{$item['id']} ({$item['tldr']}) as merged?", $item);
        }
    }

    /**
     * A table of the rows, the selected one highlighted; each column as wide as its title and its longest value.
     *
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     * @param  list<int>  $widths  0 means: the rest
     */
    protected function table(array $header, array $rows, string $empty, array $widths): Widget
    {
        if ($rows === []) {
            return Theme::text($empty, Theme::muted());
        }

        return TableWidget::default()
            ->header(TableRow::fromCells(...array_map(fn (string $title) => TableCell::fromLine(Line::fromString($title)), $header)))
            ->rows(...array_map(fn (array $row) => TableRow::fromStrings(...$row), $rows))
            ->widths(...array_map(fn (int $width, int $column) => $width === 0 ? Constraint::min(10) : Constraint::length($this->fit($header, $rows, $column, $width)), $widths, array_keys($widths)))
            ->select($this->selected)
            ->highlightStyle(Theme::highlight());
    }

    private function handleList(?string $char, ?KeyCode $code): void
    {
        $rows = $this->rows();
        match (true) {
            $code === KeyCode::Down => $this->selected = min(count($rows) - 1, $this->selected + 1),
            $code === KeyCode::Up => $this->selected = max(0, $this->selected - 1),
            $char === 'q' => ($this->quit)(),
            $char === 'b' => $this->data->nextBus(),
            $char === 'R' => $this->data->resync(),
            $char === 'S' => $this->ask('restart', "Restart the aibus server?\nAgents reconnect by themselves; a running `aibus wait` may stop once and needs to be started again."),
            default => $this->key($char, $code, $this->rows()[$this->selected] ?? null),
        };
    }

    /**
     * @param  array{purpose: string, label: string, text: string, target: mixed}  $input
     * @return array{purpose: string, label: string, text: string, target: mixed}|null the input while it stays open
     */
    private function handleInput(array $input, ?string $char, ?KeyCode $code): ?array
    {
        if ($code === KeyCode::Esc) {
            return null;
        }
        if ($code === KeyCode::Backspace) {
            return [...$input, 'text' => mb_substr($input['text'], 0, -1)];
        }
        if ($code !== KeyCode::Enter) {
            return $char !== null ? [...$input, 'text' => $input['text'].$char] : $input;
        }

        $text = trim($input['text']);
        if ($input['purpose'] === 'reply') {
            $item = $input['target'];
            $this->act('message.reply', ['bus' => $item['bus'], 'id' => $item['id'], 'type' => 'FYI', 'project' => $item['project'], 'tldr' => $text], "Replied to {$item['id']}.");
        } elseif ($input['purpose'] === 'closeAsk') {
            $item = $input['target'];
            $text === ''
                ? $this->data->message->set("Not closed: say why, or what the answer is. Nobody answered {$item['id']}.", true)
                : $this->act('message.close', ['bus' => $item['bus'], 'id' => $item['id'], 'tldr' => 'Closed by the user', 'body' => $text], "Closed {$item['id']}.");
        } else {
            $this->entered($input['purpose'], $text, $input['target']);
        }

        return null;
    }

    /**
     * @param  array{purpose: string, question: string, target: mixed}  $confirm
     */
    private function handleConfirm(array $confirm, ?string $char, ?KeyCode $code): void
    {
        if ($char === 'y') {
            $this->confirm = null;
            match ($confirm['purpose']) {
                'restart' => $this->data->restartServer(),
                'close' => $this->act('message.close', ['bus' => $confirm['target']['bus'], 'id' => $confirm['target']['id'], 'tldr' => 'Closed by the user'], "Closed {$confirm['target']['id']}."),
                'merge' => $this->act('message.merge', ['bus' => $confirm['target']['bus'], 'id' => $confirm['target']['id'], 'tldr' => 'Merged by the user'], "Marked {$confirm['target']['id']} as merged."),
                default => $this->confirmed($confirm['purpose'], $confirm['target']),
            };
        } elseif ($char === 'n' || $code === KeyCode::Esc) {
            $this->confirm = null;
        }
    }

    private function reloadThread(): void
    {
        if ($this->thread instanceof ThreadView) {
            $item = $this->data->item((string) $this->thread->item['bus'], (string) $this->thread->item['id']);
            if ($item !== null) {
                $this->thread->item = $item;
            }
        }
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
}
