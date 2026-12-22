<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use App\Aibus\Tui\BusData;
use App\Aibus\Tui\ThreadView;
use Closure;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Open (the open items: claimed first, then open and answered) or Closed (the finished items, newest first). Enter
 * shows an item with its thread; on Open, c closes, m marks a PR as merged and
 * r replies with an FYI, as the user (also in the thread).
 */
final class ItemsTab extends BusTab
{
    public function __construct(BusData $data, Closure $quit, private readonly bool $closed = false)
    {
        parent::__construct($data, $quit);
    }

    public function title(): string
    {
        return $this->closed ? 'Closed' : 'Open';
    }

    protected function rows(): array
    {
        return $this->closed ? $this->data->closed : $this->data->items;
    }

    protected function body(): Widget
    {
        $rows = array_map(fn (array $item) => [
            $item['bus'], $item['id'], $item['type'], BusData::state($item), (string) $item['project'],
            $item['poster'].' → '.($item['addressed_to'] ?? 'anyone'),
            BusData::age($this->closed ? $item['updated_at'] : $item['created_at']), $item['tldr'],
        ], $this->rows());

        return $this->closed
            ? Theme::pane('Closed', $this->table(['Bus', 'Id', 'Type', 'State', 'Project', 'From → to', 'Closed', 'TLDR'], $rows, 'Nothing closed yet.', [8, 10, 17, 10, 14, 34, 7, 0]))
            : Theme::pane('Open', $this->table(['Bus', 'Id', 'Type', 'State', 'Project', 'From → to', 'Age', 'TLDR'], $rows, 'Nothing open.', [8, 10, 17, 9, 14, 34, 5, 0]));
    }

    protected function keys(): string
    {
        return $this->closed ? 'Enter: thread' : 'Enter: thread   c: close   m: merged   r: reply (FYI)';
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        if ($row === null) {
            return;
        }
        if ($code === KeyCode::Enter) {
            $this->showItem((string) $row['bus'], (string) $row['id']);
        } elseif (! $this->closed) {
            $this->itemKeys($char, $row);
        }
    }

    protected function threadKey(?string $char): void
    {
        if ($this->thread instanceof ThreadView) {
            $this->itemKeys($char, $this->thread->item);
        }
    }
}
