<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Who watches which bus (one row per agent and bus), its session, its last sign of life, the tasks it holds and what
 * waits for it. On a remote bus also the agents of others, without a session: their last sign of life is their last
 * message. k sends it a CHECK IN REQUEST on that bus.
 */
final class AgentsTab extends BusTab
{
    public function title(): string
    {
        return 'Agents';
    }

    protected function rows(): array
    {
        return $this->data->agents;
    }

    protected function rowKey(array $row): string
    {
        return "{$row['agent']} {$row['bus']}";
    }

    protected function arrowsChangeBus(): bool
    {
        return true;
    }

    protected function body(): Widget
    {
        $rows = array_map(fn (array $agent) => [
            $agent['agent'], $agent['bus'], $agent['session'] ?? '', $agent['last_seen'], implode(', ', $agent['holds']), implode(', ', $agent['waiting']),
        ], $this->rows());

        return Theme::pane('Agents', $this->table(['Agent', 'Bus', 'Session', 'Last sign of life', 'Holds', 'Waits for it'], $rows, 'No agent watches a bus.', [20, 10, 14, 18, 30, 0]));
    }

    protected function keys(): string
    {
        return 'k: CHECK IN REQUEST';
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        if ($row !== null && $char === 'k') {
            $this->act('message.post', ['bus' => $row['bus'], 'type' => 'CHECK IN REQUEST', 'to' => $row['agent']], "Asked {$row['agent']} to check in on {$row['bus']}.");
        }
    }
}
