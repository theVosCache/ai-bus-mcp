<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use Illuminate\Support\Facades\Date;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Everything that happened, one day at a time (←→ change the day), and the cleanup of closed items (p).
 */
final class HistoryTab extends BusTab
{
    public function title(): string
    {
        return 'History';
    }

    protected function rows(): array
    {
        return $this->data->history;
    }

    protected function body(): Widget
    {
        $rows = array_map(fn (array $event) => [
            Date::parse($event['created_at'])->setTimezone(date_default_timezone_get())->format('m-d H:i'), $event['bus'], $event['type'], $event['writer'],
            (string) $event['id'],
            (($event['problems'] ?? []) !== [] ? 'does not count: '.implode(' ', $event['problems']).' · ' : '').(strtok($event['text'], "\n") ?: ''),
        ], $this->rows());

        $day = now()->subDays($this->data->daysBack)->setTimezone(date_default_timezone_get())->format('l j F');

        return Theme::pane("History · {$day}", $this->table(['When', 'Bus', 'Type', 'Writer', 'Id', 'Line 1'], $rows, 'Nothing happened yet.', [12, 10, 17, 26, 10, 0]));
    }

    protected function keys(): string
    {
        return '←→: day   p: prune closed';
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        match (true) {
            $code === KeyCode::Left => $this->changeDay(1),
            $code === KeyCode::Right => $this->changeDay(-1),
            $char === 'p' => $this->askPrune(),
            default => null,
        };
    }

    protected function confirmed(string $purpose, mixed $target): void
    {
        if ($purpose === 'prune') {
            $this->data->prune((int) $target);
        }
    }

    private function changeDay(int $step): void
    {
        $this->selected = 0;
        $this->data->changeDay($step);
    }

    /**
     * Counts the closed items older than the retention and asks before removing them (like aibus item:prune).
     */
    private function askPrune(): void
    {
        $days = (int) config('aibus.retention_days');
        $count = $this->data->prunable($days);
        if ($count === null) {
            return;
        }
        if ($count === 0) {
            $this->data->message->set("Nothing to remove: no closed item is older than {$days} days.");

            return;
        }

        $items = $count === 1 ? '1 closed item' : "{$count} closed items";
        $this->ask('prune', "Remove {$items} finished more than {$days} days ago, with ".($count === 1 ? 'its' : 'their').' messages? This cannot be undone.', $days);
    }
}
