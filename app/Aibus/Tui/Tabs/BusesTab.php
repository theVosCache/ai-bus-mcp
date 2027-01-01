<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use App\Aibus\Tui\BusView;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Every bus: where it lives, the version of the message standard it is on, who watches it and a remote bus's sync state. Enter opens the bus and its remote inside
 * the tab (Esc goes back); a adds a bus, d removes one (asks first), s makes one the default.
 */
final class BusesTab extends BusTab
{
    public function title(): string
    {
        return 'Buses';
    }

    protected function rows(): array
    {
        return $this->data->buses;
    }

    protected function rowKey(array $row): string
    {
        return (string) $row['name'];
    }

    /** This tab lists the buses itself. */
    protected function bars(): array
    {
        return [];
    }

    protected function body(): Widget
    {
        $rows = array_map(fn (array $bus) => [
            $bus['name'],
            $bus['default'] ? 'default' : '',
            "v{$bus['standard']}",
            $bus['where'] ?? 'local',
            implode(', ', $bus['watching']),
            isset($bus['sync']) ? BusView::syncLine($bus['sync']) : '',
        ], $this->rows());

        return Theme::pane('Buses', $this->table(['Bus', 'Default', 'Standard', 'Where', 'Watching', 'Sync'], $rows, 'No buses.', [16, 9, 9, 44, 22, 0]));
    }

    protected function keys(): string
    {
        return 'Enter: bus and its remote   a: add   d: remove   s: make default';
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        if ($char === 'a') {
            $this->prompt('addBus', 'New bus name');

            return;
        }
        if ($row === null) {
            return;
        }
        match (true) {
            $code === KeyCode::Enter => $this->busView = new BusView($this->data->backend, $this->data->message, (string) $row['name']),
            $char === 'd' => $this->ask('removeBus', "Remove bus '{$row['name']}' with everything on it?", $row['name']),
            $char === 's' => $this->act('bus.default', ['name' => $row['name']], "'{$row['name']}' is now the default bus."),
            default => null,
        };
    }

    protected function confirmed(string $purpose, mixed $target): void
    {
        if ($purpose === 'removeBus') {
            $this->act('bus.remove', ['name' => $target], "Removed bus '{$target}'.");
        }
    }

    protected function entered(string $purpose, string $text, mixed $target): void
    {
        if ($purpose === 'addBus') {
            $this->act('bus.add', ['name' => $text], "Added bus '{$text}'.");
        }
    }
}
