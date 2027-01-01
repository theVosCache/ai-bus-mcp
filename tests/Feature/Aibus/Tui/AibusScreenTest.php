<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\Draft;
use App\Aibus\Remote\RemoteSync;
use App\Aibus\Tui\AibusScreen;
use App\Aibus\Tui\Backend;
use App\Commands\ItemShowCommand;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\ApiBackend;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Abms\Message;
use TheVosCache\McpSuite\Abms\MessageId;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\V1\MessageFormat;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\TickResult;

beforeEach(function () {
    useBusDatabase();
    LocalTime::use('UTC');
    config(['aibus.person' => 'matthijs']);
    $this->api = new InProcessApi;
    $this->ai = fn (string $ai) => $this->api->connect('mcp', $ai);
    $this->claude = ($this->ai)('claude');
    $this->codex = ($this->ai)('codex');
    $this->api->handle($this->codex, 'watch', ['bus' => 'local']);
    $this->task = $this->api->handle($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.', 'to' => 'codex@matthijs']);

    $this->screen = new AibusScreen(new ApiBackend($this->api));
    $this->press = function (string|KeyCode ...$keys) {
        foreach ($keys as $key) {
            $this->screen->handle($key instanceof KeyCode ? CodedKeyEvent::new($key) : CharKeyEvent::new($key));
        }
    };
    $this->text = fn () => renderWidget($this->screen->build());
});

it('shows the open items with bus, type, state, writer and addressee', function () {
    expect(($this->text)())->toContain('Open')
        ->toContain($this->task['id'])
        ->toContain('TASK')
        ->toContain('claude@matthijs → codex@matthijs')
        ->toContain('Add a health check');
});

it('shows an item with its thread on Enter, and goes back on Esc', function () {
    ($this->press)(KeyCode::Enter);
    expect(($this->text)())->toContain('Thread')->toContain('Add GET /health.')->toContain("SIGNED BY: Matthijs's Claude");

    ($this->press)(KeyCode::Esc);
    expect(($this->text)())->not->toContain('Add GET /health.');
});

it('shows the times of a thread in the zone of this computer', function () {
    LocalTime::use('Asia/Tokyo');
    DB::connection('aibus')->table('events')->update(['created_at' => '2026-12-25 20:00:00']);
    ($this->press)(KeyCode::Enter);

    expect(($this->text)())->toContain('2026-12-26 05:00');
});

it('follows a round live: redraws when the server reports a change', function () {
    expect($this->screen->tick())->toBe(TickResult::Idle);

    $this->api->handle($this->codex, 'message.reply', ['id' => $this->task['id'], 'type' => 'CLAIM', 'tldr' => 'Picking this up']);

    expect($this->screen->tick())->toBe(TickResult::Redraw)
        ->and(($this->text)())->toContain('claimed');
});

it('closes an item as the user after y', function () {
    ($this->press)('c');
    expect(($this->text)())->toContain("Close local/{$this->task['id']}");

    ($this->press)('n');
    expect($this->api->handle($this->claude, 'message.get', ['id' => $this->task['id']])['state'])->toBe('open');

    ($this->press)('c', 'y');
    $item = $this->api->handle($this->claude, 'message.get', ['id' => $this->task['id']]);

    expect($item['state'])->toBe('cancelled')
        ->and(end($item['thread'])['writer'])->toBe('user@matthijs');
});

it('replies with an FYI as the user', function () {
    ($this->press)('r', ...mb_str_split('Staging deploy on Thursday'));
    ($this->press)(KeyCode::Enter);

    $item = $this->api->handle($this->claude, 'message.get', ['id' => $this->task['id']]);
    expect(end($item['thread'])['text'])->toStartWith('🤖 FYI - webshop-api - Staging deploy on Thursday');
});

it('shows the agents and what they hold, and sends a CHECK IN REQUEST', function () {
    $this->api->handle($this->codex, 'message.reply', ['id' => $this->task['id'], 'type' => 'CLAIM', 'tldr' => 'Mine']);
    $this->screen->tick();
    ($this->press)(KeyCode::Tab, KeyCode::Tab);

    expect(($this->text)())->toContain('codex@matthijs')->toContain("local/{$this->task['id']}");

    ($this->press)('k');
    expect(($this->text)())->toContain('Asked codex@matthijs to check in');

    $types = array_column($this->api->handle($this->claude, 'history', [])['events'], 'type');
    expect(array_slice($types, 0, 2))->toBe(['CHECK IN', 'CHECK IN REQUEST']);
});

it('moves an answered CHECK IN REQUEST from Open to Closed, and explains that it is not closed', function () {
    ($this->press)(KeyCode::Tab, KeyCode::Tab, 'k');
    $request = collect($this->api->handle($this->claude, 'history', [])['events'])->firstWhere('type', 'CHECK IN REQUEST');

    ($this->press)(KeyCode::BackTab, KeyCode::BackTab);
    $this->screen->tick();
    expect(($this->text)())->toContain($this->task['id'])->toContain('CHECK IN REQUEST 0')->not->toContain($request['id']);

    ($this->press)(KeyCode::Tab);
    expect(($this->text)())->toContain($request['id'])->toContain('CHECK IN REQUEST 1');
    ($this->press)(KeyCode::BackTab);

    $this->screen->showItem('local', $request['id']);
    ($this->press)('c');
    expect(($this->text)())->toContain('A CHECK IN REQUEST is not closed: it ends when the agent answers it.')->not->toContain('Confirm');
});

it('shows the history one day at a time', function () {
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab);

    expect(($this->text)())->toContain('History')->toContain('JOINED')->toContain('🤖 TASK - webshop-api');

    ($this->press)(KeyCode::Left);
    expect($this->screen->data->daysBack)->toBe(1)
        ->and(($this->text)())->toContain('Nothing happened yet.');

    ($this->press)(KeyCode::Right, KeyCode::Right);
    expect($this->screen->data->daysBack)->toBe(0);
});

it('shows an older day complete and the times in the zone of this computer', function () {
    LocalTime::use('Asia/Tokyo');
    $this->travelTo(Date::parse('2026-12-26 03:00:00', 'UTC'));
    $row = ['bus' => 'local', 'type' => 'FYI', 'writer' => 'claude@matthijs'];
    $events = DB::connection('aibus')->table('events');
    $events->insert([...$row, 'text' => 'Early on the 25th', 'created_at' => '2026-12-24 15:30:00']);
    foreach (range(1, 12) as $chunk) {
        $events->insert(array_fill(0, 100, [...$row, 'text' => 'Busy', 'created_at' => '2026-12-26 01:00:00']));
    }

    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, KeyCode::Left);

    expect(array_column($this->screen->data->history, 'text'))->toBe(['Early on the 25th'])
        ->and(($this->text)())->toContain('Friday 25 December')->toContain('12-25 00:30')->toContain('Last synced 12:00:00');
});

it('takes the day from the service when this terminal is in another zone', function () {
    LocalTime::use('Asia/Tokyo');
    $this->travelTo(Date::parse('2026-12-25 20:00:00', 'UTC'));
    DB::connection('aibus')->table('events')->update(['created_at' => '2026-12-25 19:00:00']);
    $backend = new class(new ApiBackend($this->api)) implements Backend
    {
        public function __construct(private readonly ApiBackend $service) {}

        public function call(string $method, array $params = []): array
        {
            // The service runs in New York, the terminal in Tokyo, where it is the 26th.
            LocalTime::use('America/New_York');
            try {
                return $this->service->call($method, $params);
            } finally {
                LocalTime::use('Asia/Tokyo');
            }
        }

        public function restartServer(): void {}

        public function events(): array
        {
            return [];
        }
    };
    $screen = new AibusScreen($backend);
    foreach (range(1, 3) as $tab) {
        $screen->handle(CodedKeyEvent::new(KeyCode::Tab));
    }

    expect(renderWidget($screen->build()))->toContain('Friday 25 December')->toContain('12-25 14:00')->toContain('🤖 TASK - webshop-api');
});

it('shows two sessions of one AI on different buses, and what waits for an agent', function () {
    $user = $this->api->connect('cli');
    $this->api->handle($user, 'bus.add', ['name' => 'second']);
    $other = ($this->ai)('codex');
    $this->api->handle($other, 'watch', ['bus' => 'second']);
    $this->screen->tick();
    ($this->press)(KeyCode::Tab, KeyCode::Tab);

    $text = ($this->text)();
    expect(substr_count($text, 'codex@matthijs'))->toBeGreaterThanOrEqual(2)
        ->and($text)->toContain($this->codex->attributes['default_session'])->toContain($other->attributes['default_session'])
        ->toContain("local/{$this->task['id']}");
});

it('adds a bus, makes it the default and removes it', function () {
    ($this->press)(KeyCode::BackTab, KeyCode::BackTab, 'a', ...mb_str_split('second'));
    ($this->press)(KeyCode::Enter);
    expect(($this->text)())->toContain("Added bus 'second'.");

    ($this->press)(KeyCode::Down, 's');
    expect(collect($this->api->handle($this->claude, 'bus.list', [])['buses'])->firstWhere('default', true)['name'])->toBe('second');

    ($this->press)(KeyCode::Up, 's', KeyCode::Down, 'd', 'y');
    expect(array_column($this->api->handle($this->claude, 'bus.list', [])['buses'], 'name'))->toBe(['local']);
});

it('picks a bus with b', function () {
    $user = $this->api->connect('cli');
    $this->api->handle($user, 'bus.add', ['name' => 'second']);
    $this->screen->tick();

    ($this->press)('b', 'b');

    expect($this->screen->data->bus)->toBe('second')
        ->and(($this->text)())->toContain('aibus · second')->toContain('Nothing open.');
});

it('shows a refusal in the status line', function () {
    ($this->press)(KeyCode::BackTab, KeyCode::BackTab, 'a', ...mb_str_split('Bad Name'));
    ($this->press)(KeyCode::Enter);

    expect(($this->text)())->toContain('not a bus name');
});

it('quits on q', function () {
    expect($this->screen->handle(CharKeyEvent::new('q')))->toBe(TickResult::Quit);
});

it('shows when it last synced with the server', function () {
    $this->travelTo(now()->setTime(14, 2, 31));
    $this->screen->refresh();

    // On the tab bar's top border, at the right, after the title.
    $titleRow = collect(explode("\n", ($this->text)()))->first(fn (string $line) => str_contains($line, 'aibus · all buses'));

    expect($titleRow)->toContain('Last synced '.now()->setTimezone(date_default_timezone_get())->format('H:i:s'))
        ->toContain('R: resync')
        ->and(strpos($titleRow, 'Last synced'))->toBeGreaterThan(strpos($titleRow, 'aibus · all buses'));
});

it('syncs again on R and says so', function () {
    $this->travelTo(now()->setTime(9, 0, 0));
    $this->screen->refresh();
    $this->travelTo(now()->setTime(9, 5, 0));

    ($this->press)('R');

    expect(($this->text)())->toContain('synced '.now()->setTimezone(date_default_timezone_get())->format('H:i:s'))
        ->toContain('Synced with the server.');
});

it('keeps the last good sync time when the server cannot be reached', function () {
    $this->travelTo(now()->setTime(9, 0, 0));
    $this->screen->refresh();
    $synced = now()->setTimezone(date_default_timezone_get())->format('H:i:s');

    $broken = new AibusScreen(new class implements Backend
    {
        public function call(string $method, array $params = []): array
        {
            throw new RuntimeException('The aibus server is not running.');
        }

        public function restartServer(): void {}

        public function events(): array
        {
            return [];
        }
    });

    expect(renderWidget($broken->build()))->toContain('Not synced yet')->toContain('The aibus server is not running.')
        ->and(($this->text)())->toContain("synced {$synced}");
});

it('names the resync key in the hint', function () {
    expect($this->screen->hint())->toContain('R: resync');
});

it('shows a thread as separate messages: who and when on top, an empty line between', function () {
    $this->api->handle($this->codex, 'message.reply', ['id' => $this->task['id'], 'type' => 'CLAIM', 'tldr' => 'Picking this up']);
    $this->screen->tick();
    ($this->press)(KeyCode::Enter);

    $lines = array_map('rtrim', explode("\n", ($this->text)()));
    $first = collect($lines)->search(fn (string $line) => str_contains($line, 'claude@matthijs') && str_contains($line, '#'));
    $second = collect($lines)->search(fn (string $line) => str_contains($line, 'codex@matthijs') && str_contains($line, '#'));
    $signature = collect($lines)->search(fn (string $line) => str_contains($line, "│ SIGNED BY: Matthijs's Claude"));

    expect($first)->toBeInt()
        ->and($second)->toBeGreaterThan($signature)
        ->and(trim($lines[$second - 1], ' │╭╮╰╯─'))->toBe('')
        ->and($lines[$first + 1])->toContain('│ 🤖 TASK - webshop-api');
});

it('restarts the server on S after y', function () {
    $backend = new ApiBackend($this->api);
    $screen = new AibusScreen($backend);

    $screen->handle(CharKeyEvent::new('S'));
    expect(renderWidget($screen->build()))->toContain('Restart the aibus server?');

    $screen->handle(CharKeyEvent::new('n'));
    expect($backend->restarts)->toBe(0);

    $screen->handle(CharKeyEvent::new('S'));
    $screen->handle(CharKeyEvent::new('y'));

    expect($backend->restarts)->toBe(1)
        ->and(renderWidget($screen->build()))->toContain('Restarted the aibus server.')
        ->and($screen->hint())->toContain('S: restart server');
});

it('shows the closed items on the Closed tab, next to Open, and their threads', function () {
    $this->api->handle($this->claude, 'message.reply', ['id' => $this->task['id'], 'type' => 'CLOSED', 'tldr' => 'Not needed anymore']);
    $this->screen->tick();

    expect(($this->text)())->not->toContain('Add a health check');

    ($this->press)(KeyCode::Tab);
    $text = ($this->text)();
    expect($text)->toContain('Closed')
        ->toContain($this->task['id'])
        ->toContain('cancelled')
        ->toContain('Add a health check');

    ($this->press)(KeyCode::Enter);
    expect(($this->text)())->toContain('│ 🤖 CLOSED - webshop-api - Not needed anymore');
});

it('has the tabs in the order Open, Closed, Agents, History, Buses, Settings', function () {
    expect(AibusScreen::TABS)->toBe(['Open', 'Closed', 'Agents', 'History', 'Buses', 'Settings']);
});

it('keeps the bar on every line when a long line wraps', function () {
    $long = $this->api->handle($this->claude, 'message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Who is on the bus?', 'body' => str_repeat('This is a long line that has to wrap. ', 8)]);
    $this->screen->tick();
    $this->screen->showItem('local', $long['id']);

    $lines = explode("\n", renderWidget($this->screen->build(), 70, 30));
    $body = array_values(array_filter($lines, fn (string $line) => str_contains($line, 'long line') || str_contains($line, 'has to wrap')));

    expect(count($body))->toBeGreaterThan(2);
    foreach ($body as $line) {
        expect($line)->toMatch('/^│ │ /u');
    }
});

it('scrolls a thread that is longer than the pane', function () {
    $body = implode("\n", array_map(fn (int $n) => "Line number {$n} of the body.", range(1, 40)));
    $long = $this->api->handle($this->claude, 'message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'A long question', 'body' => $body]);
    $this->screen->tick();
    $this->screen->showItem('local', $long['id']);

    $first = renderWidget($this->screen->build(), 140, 30);
    expect($first)->toContain('Line number 1 of')->not->toContain('Line number 40 of')->toContain('▼');

    ($this->press)(...array_fill(0, 6, KeyCode::Down));
    expect(renderWidget($this->screen->build(), 140, 30))->not->toContain('Line number 1 of')->toContain('Thread 7-');

    ($this->press)(KeyCode::End);
    $end = renderWidget($this->screen->build(), 140, 30);
    expect($end)->toContain('Line number 40 of')->not->toContain('▼');

    ($this->press)(KeyCode::PageDown);
    expect(renderWidget($this->screen->build(), 140, 30))->toBe($end);

    ($this->press)(KeyCode::Home);
    expect(renderWidget($this->screen->build(), 140, 30))->toBe($first);
});

it('prunes closed items from the History tab after y', function () {
    config(['aibus.retention_days' => 0]);
    $this->api->handle($this->claude, 'message.reply', ['id' => $this->task['id'], 'type' => 'CLOSED', 'tldr' => 'Not needed anymore']);
    $this->screen->tick();
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab);

    expect($this->screen->hint())->toContain('p: prune closed');

    ($this->press)('p');
    expect(($this->text)())->toContain('Remove 1 closed item finished more than 0 days ago');

    ($this->press)('n');
    expect($this->api->handle($this->claude, 'message.get', ['id' => $this->task['id']])['state'])->toBe('cancelled');

    ($this->press)('p', 'y');
    expect(($this->text)())->toContain('Removed 1 closed item.')
        ->and(fn () => $this->api->handle($this->claude, 'message.get', ['id' => $this->task['id']]))->toThrow(BusException::class);
});

it('says when there is nothing to prune', function () {
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, 'p');

    expect(($this->text)())->toContain('Nothing to remove: no closed item is older than 30 days.');
});

it('quits on Ctrl+C and Ctrl+D, which arrive as keys while the terminal is in raw mode', function (string $char) {
    expect($this->screen->handle(CharKeyEvent::new($char, KeyModifiers::CONTROL)))->toBe(TickResult::Quit);
})->with(['c', 'd']);

it('does not take other Control keys for the plain letter', function () {
    $this->screen->handle(CharKeyEvent::new('c', KeyModifiers::CONTROL | KeyModifiers::SHIFT));
    $this->screen->handle(CharKeyEvent::new('r', KeyModifiers::CONTROL));

    expect(($this->text)())->not->toContain('Close local/')->not->toContain('FYI reply to');
});

it('shows where each bus lives and a remote bus\'s sync state, and syncs the remotes on R', function () {
    $relay = new FakeRelay('matthijs', ['team']);
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $relay);
    app()->forgetInstance(RemoteSync::class);
    app()->forgetInstance(BusStore::class);
    $api = InProcessApi::restarted();
    $backend = new ApiBackend($api);
    $backend->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);
    $screen = new AibusScreen($backend);
    foreach ([KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, KeyCode::Tab] as $key) {
        $screen->handle(CodedKeyEvent::new($key));
    }

    $pulls = $relay->pulls;
    $screen->handle(CharKeyEvent::new('R'));

    expect(renderWidget($screen->build(), 160))->toContain('Where')->toContain('relay: https://relay.example.com · team')->toContain('0 waiting')
        ->and($relay->pulls)->toBe($pulls + 1);
});

it('marks a message the remote refused in the thread', function () {
    $relay = new FakeRelay('matthijs', ['team']);
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $relay);
    app()->forgetInstance(RemoteSync::class);
    app()->forgetInstance(BusStore::class);
    $api = InProcessApi::restarted();
    $backend = new ApiBackend($api);
    $backend->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);
    $relay->pushFromElsewhere('team', (new MessageFormat)->render(new Message(MessageType::Task, project: 'webshop-api', tldr: 'Add a health check', body: 'Do it.', signer: AgentId::parse('claude@anna'), id: new MessageId('TK-FFFFFF'))), 'anna');
    $backend->call('bus.sync');
    $relay->pushFromElsewhere('team', (new MessageFormat)->render(new Message(MessageType::Claim, project: 'webshop-api', tldr: 'Mine', signer: AgentId::parse('codex@anna'), id: new MessageId('TK-FFFFFF'))), 'anna');
    $codex = $api->connect('mcp', 'codex');
    $api->handle($codex, 'message.reply', ['bus' => 'team', 'id' => 'TK-FFFFFF', 'type' => 'CLAIM', 'tldr' => 'I take it']);

    $screen = new AibusScreen($backend);
    $screen->showItem('team', 'TK-FFFFFF');

    expect(renderWidget($screen->build(), 160, 40))->toContain('held by codex@anna')
        ->toContain('refused by the remote: This task is already claimed by codex@anna.');
});

it('makes the Bus column as wide as the longest bus name', function () {
    $backend = new ApiBackend($this->api);
    $backend->call('bus.add', ['name' => 'relay-team-for-everyone']);
    $fyi = $this->api->handle($this->claude, 'message.post', ['bus' => 'relay-team-for-everyone', 'type' => 'FYI', 'tldr' => 'Staging is down']);

    expect(renderWidget((new AibusScreen($backend))->build(), 160))->toContain('relay-team-for-everyone '.$fyi['id']);
});

it('renders every tab at a fixed size, with data and empty', function () {
    $headers = ['Open' => 'TLDR', 'Closed' => 'Nothing closed yet.', 'Agents' => 'Last sign of life', 'History' => 'Line 1', 'Buses' => 'Watching', 'Settings' => 'Show items as'];
    foreach ($headers as $tab => $shown) {
        expect($this->screen->viewer->activeTab()->title())->toBe($tab)
            ->and(renderWidget($this->screen->build(), 110, 30))->toContain($shown);
        ($this->press)(KeyCode::Tab);
    }

    useBusDatabase();
    $empty = new AibusScreen(new ApiBackend(InProcessApi::restarted()));
    $texts = ['Nothing open.', 'Nothing closed yet.', 'No agent watches a bus.', 'Nothing happened yet.', 'local', 'Show items as'];
    foreach ($texts as $text) {
        expect(renderWidget($empty->build(), 110, 30))->toContain($text);
        $empty->handle(CodedKeyEvent::new(KeyCode::Tab));
    }
});

it('switches tabs with Tab and Shift+Tab, also from an open thread, and keeps the thread on its tab', function () {
    ($this->press)(KeyCode::Enter);
    ($this->press)(KeyCode::Tab);
    expect($this->screen->viewer->activeTab()->title())->toBe('Closed');

    ($this->press)(KeyCode::BackTab);
    expect($this->screen->viewer->activeTab()->title())->toBe('Open')
        ->and(($this->text)())->toContain('Add GET /health.');
});

it('closes a view with Esc and quits on Esc twice from a list', function () {
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, KeyCode::Enter);
    expect(($this->text)())->toContain('Bus · local');

    expect($this->screen->handle(CodedKeyEvent::new(KeyCode::Esc)))->not->toBe(TickResult::Quit)
        ->and(($this->text)())->not->toContain('Bus · local');

    expect($this->screen->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Redraw)
        ->and($this->screen->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Quit);
});

it('shows how many review places of a PR are taken and by whom, and the version of a bus', function () {
    $pr = $this->api->handle($this->claude, 'message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Cache the products', 'body' => 'Look.', 'refs' => ['https://example.com/1'], 'reviewers' => 2]);
    $this->api->handle($this->codex, 'message.reply', ['id' => $pr['id'], 'type' => 'CLAIM', 'tldr' => 'Mine']);
    $this->screen->tick();
    expect(($this->text)())->toContain('in review, 0/2 approved');

    $this->screen->showItem('local', $pr['id']);
    expect(($this->text)())->toContain('reviewers 1/2: codex@matthijs');

    ($this->press)(KeyCode::Esc, KeyCode::Tab, KeyCode::Tab);
    expect(($this->text)())->toContain("local/{$pr['id']}");

    ($this->press)(KeyCode::Tab, KeyCode::Tab);
    expect(($this->text)())->toContain('Standard')->toContain('v2');
});

it('marks a PR of the user\'s own agent as merged with m, after y', function () {
    $pr = $this->api->handle($this->claude, 'message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Cache the products', 'body' => 'Look.', 'refs' => ['https://example.com/1']]);
    $state = fn () => $this->api->handle($this->claude, 'message.get', ['id' => $pr['id']])['state'];
    $this->screen->tick();
    $this->screen->showItem('local', $pr['id']);

    ($this->press)('m');
    expect(($this->text)())->toContain("Mark local/{$pr['id']} (Cache the products) as merged?");
    ($this->press)('n');
    expect($state())->toBe('open');
    ($this->press)('m', 'y');
    expect($state())->toBe('merged');
});

it('does not offer to merge a PR of someone else, or something that is no PR', function () {
    $pr = app(BusStore::class)->post('local', Draft::fromArray(['type' => 'PR', 'project' => 'x', 'tldr' => 'Theirs', 'body' => 'Look.', 'refs' => ['https://example.com/1']]), AgentId::parse('claude@anna'));
    $this->screen->data->refresh();

    $this->screen->showItem('local', $pr->id);
    ($this->press)('m');
    expect(($this->text)())->toContain('Only a PR of your own agents')->not->toContain('Confirm');

    $this->screen->showItem('local', $this->task['id']);
    ($this->press)('m');
    expect(($this->text)())->toContain('Only a PR is merged.');
});

it('asks for the answer or the reason before it closes an ASK nobody answered', function () {
    $ask = $this->api->handle($this->claude, 'message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Which PHP?', 'body' => 'For production.']);
    $thread = fn () => $this->api->handle($this->claude, 'message.get', ['id' => $ask['id']]);
    $this->screen->tick();
    $this->screen->showItem('local', $ask['id']);

    ($this->press)('c', KeyCode::Enter);
    expect($thread()['state'])->toBe('open')->and(($this->text)())->toContain('Not closed');

    ($this->press)('c', ...mb_str_split('PHP 8.3'));
    expect(($this->text)())->toContain('the reason, or the answer');
    ($this->press)(KeyCode::Enter);
    expect($thread()['state'])->toBe('closed')->and($thread()['thread'][1]['text'])->toContain("\nPHP 8.3\n");
});

it('marks a message that does not count', function () {
    DB::connection('aibus')->table('events')->where('item_id', $this->task['id'])->update(['problems' => json_encode(['It has no body.'])]);
    $this->screen->showItem('local', $this->task['id']);

    expect(($this->text)())->toContain('does not follow the standard, does not count: It has no body.');
    expect(ItemShowCommand::remoteNote(['problems' => ['It has no body.']]))->toContain('does not follow the standard, does not count: It has no body.');
});

it('says in the status line what the remote did with a message', function () {
    $relay = new FakeRelay('matthijs', ['team']);
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $relay);
    $api = InProcessApi::restarted();
    $backend = new ApiBackend($api);
    $backend->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);
    $claude = $api->connect('mcp', 'claude');
    $post = fn () => $api->handle($claude, 'message.post', ['bus' => 'team', 'type' => 'PR', 'project' => 'x', 'tldr' => 'Cache it', 'body' => 'Look.', 'refs' => ['https://example.com/1']])['id'];
    [$gone, $waits] = [$post(), $post()];
    $this->screen = new AibusScreen($backend);

    // Closed on another laptop, before this one read it.
    $relay->pushFromElsewhere('team', "🤖 CLOSED - x - Not needed\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - {$gone}", 'matthijs');
    $this->screen->showItem('team', $gone);
    ($this->press)('m', 'y');
    expect(($this->text)())->toContain('The remote refused it, so it does not count: This PR is already closed.')->not->toContain("Marked {$gone}");

    $relay->online = false;
    $this->screen->showItem('team', $waits);
    ($this->press)('m', 'y');
    expect(($this->text)())->toContain("Marked {$waits} as merged. Not sent yet");
});

it('marks what does not count on the History tab, also an opening message without an item', function () {
    DB::connection('aibus')->table('events')->where('item_id', $this->task['id'])->update(['problems' => json_encode(['It has no body.'])]);
    $this->screen->data->refresh();
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab);

    expect(($this->text)())->toContain('does not count: It has no body.');
});
