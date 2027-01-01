<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Tui\Tabs\AgentsTab;
use App\Aibus\Tui\Tabs\BusesTab;
use App\Aibus\Tui\Tabs\BusTab;
use App\Aibus\Tui\Tabs\HistoryTab;
use App\Aibus\Tui\Tabs\ItemsTab;
use App\Aibus\Tui\Tabs\SettingsTab;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TickResult;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * `aibus tui` on the TUI package: a TabbedViewer with the tabs Open, Closed, Agents, History, Buses and Settings. The title is
 * the bus shown, right of the tab bar is when it last synced with the service. It redraws when the service reports a
 * change; it never polls. The user acts as user@<person>.
 */
final class AibusScreen
{
    public const array TABS = ['Open', 'Closed', 'Agents', 'History', 'Buses', 'Settings'];

    public readonly BusData $data;

    public readonly TabbedViewer $viewer;

    private ?TabbedViewer $quitting = null;

    public function __construct(Backend $backend, ?TimingLog $timing = null)
    {
        $status = new StatusMessage;
        $this->data = new BusData($backend, $status);
        // The tabs are made by the viewer, which does not exist yet: q asks it to quit once it does.
        $quit = function (): void {
            $this->quitting?->requestQuit();
        };
        $this->viewer = new TabbedViewer(
            fn (): string => $this->data->title(),
            fn (): array => [
                new ItemsTab($this->data, $quit),
                new ItemsTab($this->data, $quit, closed: true),
                new AgentsTab($this->data, $quit),
                new HistoryTab($this->data, $quit),
                new BusesTab($this->data, $quit),
                new SettingsTab($this->data, $quit),
            ],
            $status,
            $timing,
            rightTitle: fn (): string => $this->data->syncLine(),
        );
        $this->quitting = $this->viewer;
    }

    public static function viewer(Backend $backend, ?TimingLog $timing = null): TabbedViewer
    {
        return (new self($backend, $timing))->viewer;
    }

    public function handle(object $event): TickResult
    {
        return $this->viewer->handle($event);
    }

    public function build(): Widget
    {
        return $this->viewer->build();
    }

    public function tick(): TickResult
    {
        return $this->viewer->tick();
    }

    /**
     * Loads everything again from the service.
     */
    public function refresh(): void
    {
        $this->data->refresh();
    }

    /**
     * The keys of the active tab, as the status line shows them.
     */
    public function hint(): string
    {
        return $this->viewer->activeTab()->hint();
    }

    public function status(): StatusMessage
    {
        return $this->viewer->status();
    }

    /**
     * Shows an item with its thread in the active tab.
     */
    public function showItem(string $bus, string $id): void
    {
        $tab = $this->viewer->activeTab();
        if ($tab instanceof BusTab) {
            $tab->showItem($bus, $id);
        }
    }
}
