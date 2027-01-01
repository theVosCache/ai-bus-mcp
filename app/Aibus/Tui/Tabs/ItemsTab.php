<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use App\Aibus\Tui\BusData;
use App\Aibus\Tui\ItemCard;
use App\Aibus\Tui\ThreadView;
use App\Aibus\Tui\TuiSettings;
use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\CardList;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Open (the open items: claimed first, then open and answered) or Closed (the finished items, newest first), of one type or of
 * all (t and T). As a table Enter shows an item with its thread. As cards (the Settings tab) the thread of the chosen item
 * is next to them: Enter goes into it, where ↑↓ scroll its text, and Enter again goes back. f shows a thread over the full
 * width. On Open, c closes, m marks a PR as merged and r replies with an FYI, as the user (also in the thread).
 */
final class ItemsTab extends BusTab
{
    /** From this width the thread fits next to the cards. */
    private const int BESIDE_FROM = 90;

    private const int CARDS_PERCENT = 45;

    /** Below this width the table leaves out the project when a state is longer than this. */
    private const int NARROW = 100;

    private const int SHORT_STATE = 10;

    private readonly CardList $cards;

    /** The thread next to the cards, and of which item and load of the data it is. */
    private ?ThreadView $beside = null;

    private string $besideOf = '';

    /** Whether the thread was next to the cards when the screen was last drawn. */
    private bool $showsBeside = false;

    /** The keys go to the thread next to the cards. */
    private bool $inThread = false;

    public function __construct(BusData $data, Closure $quit, private readonly bool $closed = false)
    {
        parent::__construct($data, $quit);
        $this->cards = new CardList;
    }

    public function title(): string
    {
        return $this->closed ? 'Closed' : 'Open';
    }

    public function handle(object $event): void
    {
        $this->followChosen();
        if ($this->isBusy()) {
            parent::handle($event);
        } elseif ($event instanceof MouseEvent) {
            if ($this->showsBeside) {
                $this->beside?->scroll($event);
            }
        } elseif ($this->isInThread() && $this->beside?->scroll($event) === true) {
            // Scrolled.
        } elseif ($this->isInThread() && $event instanceof CharKeyEvent && $event->char === 'q' && $event->modifiers === KeyModifiers::NONE) {
            $this->inThread = false;
        } else {
            parent::handle($event);
        }
    }

    public function takesEscape(): bool
    {
        return $this->isInThread() || parent::takesEscape();
    }

    public function hint(): string
    {
        return $this->isInThread() && ! $this->isBusy()
            ? 'Enter: back to the cards   ↑↓ PgUp PgDn Home End: scroll   f: full width   '.$this->threadKeys()
            : parent::hint();
    }

    protected function rows(): array
    {
        return $this->data->ofType($this->all());
    }

    protected function rowKey(array $row): string
    {
        return "{$row['bus']}/{$row['id']}";
    }

    protected function arrowsChangeBus(): bool
    {
        return ! $this->isInThread();
    }

    protected function bars(): array
    {
        return [...parent::bars(), $this->data->typeBar($this->all())];
    }

    protected function body(): Widget
    {
        if (TuiSettings::showsCards()) {
            return $this->cards();
        }
        $this->showsBeside = false;

        return BufferWidget::new(fn (BufferContext $context) => $context->draw(Theme::pane($this->title(), $this->itemTable($context->area->width))));
    }

    protected function keys(): string
    {
        return 'Enter: thread   t/T: type   '.(TuiSettings::showsCards() ? 'f: full width   ' : '').($this->closed ? '' : 'c: close   m: merged   r: reply (FYI)   ');
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        if ($char === 't' || $char === 'T') {
            $this->data->nextType($char === 't' ? 1 : -1);
            $this->chooseFirst();
        } elseif ($row === null) {
            return;
        } elseif ($code === KeyCode::Enter && $this->showsBeside) {
            $this->inThread = ! $this->inThread;
        } elseif ($code === KeyCode::Esc) {
            $this->inThread = false;
        } elseif ($char === 'f' && $this->showsBeside) {
            // Not what was drawn last: another one can be chosen since.
            $this->thread = $this->besideOf($row);
        } elseif ($code === KeyCode::Enter || $char === 'f') {
            $this->showItem((string) $row['bus'], (string) $row['id']);
        } elseif (! $this->closed || ($char === 'r' && $this->isInThread())) {
            $this->itemKeys($char, $row);
        }
    }

    protected function threadKey(?string $char): void
    {
        // A finished item still takes an FYI, and nothing else.
        if ($this->thread instanceof ThreadView && (! $this->closed || $char === 'r')) {
            $this->itemKeys($char, $this->thread->item);
        }
    }

    protected function threadKeys(): string
    {
        return $this->closed ? 'r: reply (FYI)' : parent::threadKeys();
    }

    protected function keepsListKeys(): bool
    {
        return ! $this->isInThread();
    }

    protected function lostChosen(): void
    {
        // Another item is chosen now: the keys must not go on in a thread the user did not open.
        $this->inThread = false;
    }

    private function itemTable(int $width): Widget
    {
        $rows = array_map(fn (array $item): array => [
            'Bus' => (string) $item['bus'],
            'Id' => (string) $item['id'],
            'Type' => (string) $item['type'],
            'State' => BusData::state($item),
            'Project' => (string) $item['project'],
            'From → to' => $item['poster'].' → '.($item['addressed_to'] ?? 'anyone'),
            $this->closed ? 'Closed' : 'Age' => $this->age($item),
            'TLDR' => (string) $item['tldr'],
        ], $this->rows());
        $widths = ['Bus' => 8, 'Id' => 10, 'Type' => 17, 'State' => 10, 'Project' => 14, 'From → to' => 34, $this->closed ? 'Closed' : 'Age' => 7, 'TLDR' => 0];

        // How far a review is can be long. In a small window the project makes room for it, or the age and the addressee would go.
        if ($width < self::NARROW && max([0, ...array_map(fn (array $row): int => mb_strlen($row['State']), $rows)]) > self::SHORT_STATE) {
            unset($widths['Project']);
            $rows = array_map(fn (array $row): array => array_diff_key($row, ['Project' => '']), $rows);
        }

        return $this->table(array_keys($widths), array_map(array_values(...), $rows), $this->nothing(), array_values($widths));
    }

    private function isInThread(): bool
    {
        return $this->inThread && $this->showsBeside && TuiSettings::showsCards() && $this->rows() !== [];
    }

    /**
     * The items of every type.
     *
     * @return list<array<string, mixed>>
     */
    private function all(): array
    {
        return $this->closed ? $this->data->closed : $this->data->items;
    }

    private function nothing(): string
    {
        return ($this->closed ? 'Nothing closed yet' : 'Nothing open').($this->data->type !== null ? " of type {$this->data->type}." : '.');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function age(array $item): string
    {
        return BusData::age($this->closed ? $item['updated_at'] : $item['created_at']);
    }

    private function cards(): Widget
    {
        $rows = $this->rows();
        $list = $this->cards->widget(
            $this->title(),
            array_fill(0, count($rows), ItemCard::HEIGHT),
            $this->selected,
            fn (int $index, int $width, int $height, bool $chosen): Widget => ItemCard::card($rows[$index], $this->age($rows[$index]), $width, $chosen, ! $this->isInThread()),
            fn (int $index, int $width, bool $chosen): Line => ItemCard::row($rows[$index], $this->age($rows[$index]), $width, $chosen),
            $this->nothing(),
            focused: ! $this->isInThread(),
        );

        // Only a widget that draws itself knows whether there is room for the thread.
        return BufferWidget::new(function (BufferContext $context) use ($list, $rows): void {
            $area = $context->area;
            $this->showsBeside = $area->width >= self::BESIDE_FROM && $rows !== [];
            $thread = $this->showsBeside ? $this->besideOf($rows[$this->selected]) : null;
            if (! $this->showsBeside) {
                $context->draw($list);

                return;
            }
            $left = intdiv($area->width * self::CARDS_PERCENT, 100);
            $context->draw($list, Area::fromScalars($area->left(), $area->top(), max(0, $left), $area->height));
            $context->draw(
                $thread?->widget($this->isInThread()) ?? Theme::pane('Thread', Theme::text('It could not be loaded: R tries again.', Theme::muted())),
                Area::fromScalars(max(0, $area->left() + $left), $area->top(), max(0, $area->width - $left), $area->height),
            );
        });
    }

    /**
     * The thread of the chosen item: loaded when another one is chosen, and again when something changed.
     *
     * @param  array<string, mixed>  $row
     */
    private function besideOf(array $row): ?ThreadView
    {
        $of = $this->rowKey($row).' '.$this->data->version;
        if ($of !== $this->besideOf) {
            $this->besideOf = $of;
            $item = $this->data->item((string) $row['bus'], (string) $row['id']);
            if ($item !== null && $this->beside instanceof ThreadView && $this->rowKey($this->beside->item) === $this->rowKey($item)) {
                $this->beside->item = $item; // keeps its scroll position
            } else {
                $this->beside = $item !== null ? new ThreadView($item) : null;
            }
        }

        return $this->beside;
    }
}
