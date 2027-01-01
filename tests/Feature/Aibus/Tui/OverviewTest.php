<?php

declare(strict_types=1);

use App\Aibus\Tui\AibusScreen;
use App\Aibus\Tui\Backend;
use App\Aibus\Tui\ThreadView;
use App\Aibus\Tui\TuiSettings;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use Tests\Support\ApiBackend;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\Testing\Render;
use TheVosCache\McpSuite\Tui\TickResult;

/*
 * The bus bar (BUS-7), the cards with the thread next to them and the type bar (BUS-8), in both styles of the Settings tab.
 */
beforeEach(function () {
    useBusDatabase();
    LocalTime::use('UTC');
    app()->instance('mcp-suite-common.env_file', config('aibus.home').'/.env');
    config(['aibus.person' => 'matthijs']);
    $this->api = new InProcessApi;
    $this->claude = $this->api->connect('mcp', 'claude');
    $this->codex = $this->api->connect('mcp', 'codex');
    $this->api->handle($this->api->connect('cli'), 'bus.add', ['name' => 'team']);
    $this->post = fn (string $type, string $tldr, string $bus = 'local', array $more = []): string => $this->api->handle($this->claude, 'message.post', [
        'bus' => $bus, 'type' => $type, 'project' => 'webshop-api', 'tldr' => $tldr, 'body' => "The body of {$tldr}.", ...($type === 'PR' ? ['refs' => ['https://example.com/1']] : []), ...$more,
    ])['id'];
    $this->open = function (string $style): void {
        config(['aibus.tui_items' => $style]);
        $this->screen = new AibusScreen(new ApiBackend($this->api));
    };
    $this->press = function (string|KeyCode ...$keys): void {
        foreach ($keys as $key) {
            $this->screen->handle($key instanceof KeyCode ? CodedKeyEvent::new($key) : CharKeyEvent::new($key));
        }
    };
    $this->text = fn (int $width = 120, int $height = 40): string => renderWidget($this->screen->build(), $width, $height);
});

it('shows every bus with its open items, and goes through them both ways', function (string $style) {
    ($this->post)('TASK', 'One');
    ($this->post)('TASK', 'Two', 'team');
    ($this->post)('ASK', 'Three', 'team');
    ($this->open)($style);

    expect(($this->text)())->toContain('╭Bus')->toContain('All buses (3) │ local (1) │ team (2)');

    ($this->press)('b');
    expect($this->screen->data->bus)->toBe('local')->and(($this->text)())->toContain('All buses (3) │ local (1) │ team (2)')->toContain('One')->not->toContain('Two');
    ($this->press)(KeyCode::Right);
    expect($this->screen->data->bus)->toBe('team')->and(($this->text)())->toContain('Two')->not->toContain('One');
    ($this->press)(KeyCode::Right);
    expect($this->screen->data->bus)->toBeNull();
    ($this->press)('B');
    expect($this->screen->data->bus)->toBe('team');
    ($this->press)(KeyCode::Left);
    expect($this->screen->data->bus)->toBe('local');
})->with(['table', 'cards']);

it('has the bus bar on Agents and History but not on Buses and Settings, and keeps the arrows of History', function () {
    ($this->open)('table');
    $bar = fn (): bool => str_contains(($this->text)(), 'All buses (0)');

    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Right);
    expect($this->screen->viewer->activeTab()->title())->toBe('Agents')->and($bar())->toBeTrue()->and($this->screen->data->bus)->toBe('local');

    ($this->press)(KeyCode::Tab, KeyCode::Left);
    expect($bar())->toBeTrue()->and($this->screen->data->daysBack)->toBe(1)->and($this->screen->data->bus)->toBe('local');
    ($this->press)('B');
    expect($this->screen->data->bus)->toBeNull();

    ($this->press)(KeyCode::Tab);
    expect($bar())->toBeFalse();
    ($this->press)(KeyCode::Tab);
    expect($bar())->toBeFalse();
});

it('follows the counts live, and leaves them out for a server that does not say them yet', function () {
    ($this->open)('table');
    expect(($this->text)())->toContain('local (0)');
    ($this->post)('FYI', 'News');
    expect($this->screen->tick())->toBe(TickResult::Redraw)->and(($this->text)())->toContain('All buses (1) │ local (1)');

    $older = new class(new ApiBackend($this->api)) implements Backend
    {
        public function __construct(private readonly ApiBackend $backend) {}

        public function call(string $method, array $params = []): array
        {
            $answer = $this->backend->call($method, $params);
            if ($method === 'status') {
                $answer['buses'] = array_map(fn (array $bus): array => array_diff_key($bus, ['open' => 0]), $answer['buses']);
            }

            return $answer;
        }

        public function restartServer(): void {}

        public function events(): array
        {
            return [];
        }
    };
    expect(renderWidget((new AibusScreen($older))->build(), 120, 40))->toContain('All buses │ local │ team');
});

it('shows one type with t and T, with counts, also after a switch to Closed', function (string $style) {
    ($this->post)('TASK', 'Work');
    ($this->post)('PR', 'Code');
    $closed = ($this->post)('ASK', 'Question');
    $this->api->handle($this->claude, 'message.close', ['id' => $closed, 'tldr' => 'Found it', 'body' => 'In the docs.']);
    ($this->open)($style);

    expect(($this->text)())->toContain('All 2 │ TASK 1 │ PR 1 │ ASK 0 │ FYI 0 │ CHECK IN REQUEST 0')->toContain('Work')->toContain('Code');

    ($this->press)('t', 't');
    expect(($this->text)())->toContain('Code')->not->toContain('Work');
    ($this->press)('t');
    expect(($this->text)())->toContain('Nothing open of type ASK.');

    ($this->press)(KeyCode::Tab);
    expect(($this->text)())->toContain('All 1 │ TASK 0 │ PR 0 │ ASK 1')->toContain('Question');
    ($this->press)('T', 'T', 'T', 'T');
    expect($this->screen->data->type)->toBe('CHECK IN REQUEST')->and(($this->text)())->toContain('Nothing closed yet of type CHECK IN REQUEST.');
})->with(['table', 'cards']);

it('shows cards with the thread of the chosen one next to them', function () {
    ($this->post)('TASK', 'Correct the name of the database in the configuration of every environment, and then also in the documentation that tells about it', more: ['to' => 'codex@matthijs']);
    ($this->post)('PR', 'Newest');
    ($this->open)('cards');

    $text = ($this->text)();
    expect($text)->toContain('> local · ')->toContain('TASK · webshop-api')->toContain('claude@matthijs → codex@matthijs')->toContain('and then also…')
        ->toContain('open 0/1')->toContain('╭Thread')->toContain('The body of Newest.')->not->toContain('The body of Correct');

    ($this->press)(KeyCode::Down);
    expect(($this->text)())->toContain('The body of Correct')->not->toContain('The body of Newest.');
});

it('goes into the thread with Enter, scrolls it there, and goes back with Enter or Esc', function () {
    ($this->post)('TASK', 'Older');
    ($this->post)('TASK', 'Long', more: ['body' => implode("\n", array_map(fn (int $line): string => "line {$line}.", range(1, 60)))]);
    ($this->open)('cards');
    $frame = function (int $x): mixed {
        // The frames under the tab bar, the two bars and, for the cards, their title.
        return Render::buffer($this->screen->build(), 120, 40)->get(Position::at($x, $x === 0 ? 10 : 9))->fg;
    };
    expect(($this->text)())->toContain('line 1.')->and($frame(0))->toBe(AnsiColor::LightCyan)->and($frame(54))->toBe(AnsiColor::DarkGray);

    ($this->press)(KeyCode::Enter);
    expect($frame(0))->toBe(AnsiColor::DarkGray)->and($frame(54))->toBe(AnsiColor::LightCyan)
        ->and($this->screen->hint())->toContain('Enter: back to the cards');
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Down, KeyCode::Down, KeyCode::Down);
    expect(($this->text)())->not->toContain('line 1.')->toContain('line 4.')->toContain('> local');

    // Something changes meanwhile: it stays where it was.
    ($this->post)('FYI', 'Something else');
    $this->screen->tick();
    expect(($this->text)())->not->toContain('line 1.')->toContain('line 4.');

    ($this->press)(KeyCode::Enter, KeyCode::Up, KeyCode::Up);
    expect(($this->text)())->not->toContain('line 4.');

    ($this->press)(KeyCode::Enter);
    expect($this->screen->handle(CodedKeyEvent::new(KeyCode::Esc)))->toBe(TickResult::Redraw)
        ->and($frame(0))->toBe(AnsiColor::LightCyan)
        ->and(($this->text)())->not->toContain('Press Esc again');
});

it('shows the thread over the full width with f, and goes back to where it was', function () {
    ($this->post)('TASK', 'Work');
    ($this->open)('cards');
    ($this->text)();

    ($this->press)('f');
    expect(($this->text)())->toContain('The body of Work.')->not->toContain('> local')->not->toContain('╭Bus')->not->toContain('╭Type');
    ($this->press)('f');
    expect(($this->text)())->toContain('> local')->toContain('╭Bus');

    ($this->press)(KeyCode::Enter, 'f', KeyCode::Esc);
    ($this->text)();
    expect($this->screen->hint())->toContain('Enter: back to the cards');
});

it('closes, merges and replies from the cards and from the thread next to them', function () {
    $id = ($this->post)('TASK', 'Work');
    ($this->open)('cards');
    ($this->text)();
    ($this->press)('r', ...mb_str_split('Hi there'), ...[KeyCode::Enter]);
    expect(($this->text)())->toContain('FYI - webshop-api - Hi there');

    ($this->press)(KeyCode::Enter, 'c');
    expect(($this->text)())->toContain("Close local/{$id}");
    ($this->press)('y');

    expect($this->api->handle($this->claude, 'message.get', ['id' => $id])['state'])->toBe('cancelled')
        ->and(($this->text)())->toContain('Nothing open.')
        ->and($this->screen->hint())->not->toContain('back to the cards');
});

it('keeps the same item chosen when others come and go', function (string $style) {
    $first = ($this->post)('TASK', 'First');
    $second = ($this->post)('TASK', 'Second');
    ($this->open)($style);
    ($this->press)(KeyCode::Down);
    ($this->post)('TASK', 'Third');
    $this->screen->tick();

    // Also without a draw in between: c must be about the chosen one.
    ($this->press)('c');
    expect(($this->text)())->toContain("Close local/{$first}");
    ($this->press)('n');

    $this->api->handle($this->claude, 'message.close', ['id' => $second, 'tldr' => 'Not needed']);
    $this->screen->tick();
    ($this->press)('c');
    expect(($this->text)())->toContain("Close local/{$first}");
})->with(['table', 'cards']);

it('leaves the thread when its item is gone from the list', function () {
    ($this->post)('TASK', 'First');
    $second = ($this->post)('TASK', 'Second');
    ($this->open)('cards');
    ($this->text)();
    ($this->press)(KeyCode::Enter);
    expect($this->screen->hint())->toContain('back to the cards');

    $this->api->handle($this->claude, 'message.close', ['id' => $second, 'tldr' => 'Not needed']);
    $this->screen->tick();
    expect(($this->text)())->toContain('The body of First.')->and($this->screen->hint())->not->toContain('back to the cards');
});

it('makes the most of a small window', function () {
    foreach (range(1, 6) as $number) {
        ($this->post)('TASK', "Number {$number}");
    }
    ($this->open)('cards');

    // 24 lines: the bars without a frame, and no room for a thread next to the cards at 80 columns.
    $text = ($this->text)(80, 24);
    expect($text)->not->toContain('╭Bus')->toContain(' Bus: All buses (6)')->toContain(' Type: All 6')->toContain('> local')->not->toContain('The body of');
    ($this->press)(KeyCode::Enter);
    expect(($this->text)(80, 24))->toContain('The body of Number 6.')->not->toContain('> local');
    ($this->press)(KeyCode::Enter);
    expect(($this->text)(80, 24))->toContain('> local');

    // Too low for two cards: a line for each item.
    expect(($this->text)(80, 18))->toContain('· Number 6')->toContain('· Number 2')->not->toContain('claude@matthijs → anyone');
});

it('opens the thread over the full width from the table, with Enter to go back', function () {
    ($this->post)('TASK', 'Work');
    ($this->open)('table');
    ($this->press)(KeyCode::Enter);
    expect(($this->text)())->toContain('The body of Work.');
    ($this->press)(KeyCode::Enter);
    expect(($this->text)())->not->toContain('The body of Work.')->toContain('TLDR');
});

it('draws every tab at every size without an error, in both styles', function (string $style) {
    ($this->post)('TASK', '日本語 and a long text that does not fit on one line of a card, so it goes on at the next one and then ends');
    ($this->post)('PR', 'Code');
    ($this->open)($style);
    foreach (AibusScreen::TABS as $tab) {
        expect($this->screen->viewer->activeTab()->title())->toBe($tab);
        foreach ([[40, 12], [80, 24], [90, 30], [120, 29], [200, 60]] as [$width, $height]) {
            ($this->text)($width, $height);
        }
        ($this->press)(KeyCode::Tab);
    }
})->with(['table', 'cards']);

it('changes the style at once on the Settings tab, and saves it', function () {
    touch(config('aibus.home').'/.env');
    ($this->post)('TASK', 'Work');
    ($this->open)('table');
    ($this->press)(KeyCode::BackTab);
    expect(($this->text)())->toContain('Show items as')->toContain('[Table]');

    ($this->press)(KeyCode::Right);
    expect(($this->text)())->toContain('[Cards]')->toContain('Open and Closed show their items as cards.')
        ->and(file_get_contents(config('aibus.home').'/.env'))->toBe("AIBUS_TUI_ITEMS=cards\n");
    ($this->press)(KeyCode::Tab);
    expect(($this->text)())->toContain('> local · ');

    ($this->press)(KeyCode::BackTab, KeyCode::Enter, KeyCode::Tab);
    expect(($this->text)())->toContain('TLDR')->and(TuiSettings::showsCards())->toBeFalse()
        ->and(file_get_contents(config('aibus.home').'/.env'))->toBe("AIBUS_TUI_ITEMS=table\n");
});

it('opens the chosen thread with f, also when nothing was drawn since the choice', function () {
    $older = ($this->post)('TASK', 'Older');
    ($this->post)('TASK', 'Newer');
    ($this->open)('cards');
    ($this->text)();

    // A held key: the terminal gives several keys before the screen is drawn again.
    ($this->press)(KeyCode::Down, 'f');
    expect(($this->text)())->toContain('The body of Older.')->not->toContain('The body of Newer.');
    ($this->press)('c');
    expect(($this->text)())->toContain("Close local/{$older}");
});

it('goes back to the cards when another type or bus is chosen', function (string|KeyCode $key) {
    ($this->post)('TASK', 'Work');
    ($this->post)('PR', 'Code');
    ($this->open)('cards');
    ($this->text)();
    ($this->press)(KeyCode::Enter);
    expect($this->screen->hint())->toContain('back to the cards');

    ($this->press)($key);
    ($this->text)();
    expect($this->screen->hint())->not->toContain('back to the cards');
})->with(['t', 'T', 'b', 'B']);

it('goes back to the cards with q, and quits only from there', function () {
    ($this->post)('TASK', 'Work');
    ($this->open)('cards');
    ($this->text)();
    ($this->press)(KeyCode::Enter);

    expect($this->screen->handle(CharKeyEvent::new('q')))->toBe(TickResult::Redraw)
        ->and($this->screen->hint())->not->toContain('back to the cards')
        ->and($this->screen->handle(CharKeyEvent::new('q')))->toBe(TickResult::Quit);
});

it('still takes an FYI in a closed thread, and names only the keys that work there', function (string $style) {
    $id = ($this->post)('TASK', 'Work');
    $this->api->handle($this->claude, 'message.close', ['id' => $id, 'tldr' => 'Not needed']);
    ($this->open)($style);
    ($this->press)(KeyCode::Tab);
    ($this->text)();
    ($this->press)(KeyCode::Enter);
    expect($this->screen->hint())->toContain('r: reply (FYI)')->not->toContain('c: close');

    ($this->press)('c', 'm', 'r', ...mb_str_split('Good to know'));
    ($this->press)(KeyCode::Enter);
    expect(array_column($this->api->handle($this->claude, 'message.get', ['id' => $id])['thread'], 'type'))->toBe(['TASK', 'CLOSED', 'FYI']);
})->with(['table', 'cards']);

it('shows a thread to its last line in a narrow pane, whatever its lines are', function () {
    $event = fn (int $number, array $more = []): array => ['event' => $number, 'writer' => 'an-ai-with-a-long-name@somebody', 'created_at' => '2027-01-01T10:00:00+00:00', 'text' => "message {$number} 🤖🤖🤖 日本語日本語日本語日本語日本語日本語日本語日本語", ...$more];
    $thread = new ThreadView(['bus' => 'local', 'id' => 'PR-A1B2C3', 'type' => 'PR', 'state' => 'open', 'holder' => null, 'reviewers' => 2, 'places' => ['an-ai-with-a-long-name@somebody'], 'thread' => [
        $event(1), $event(2, ['problems' => ['This is a long reason why the message does not count, which takes more than one line.']]),
        $event(3, ['remote' => 'refused', 'remote_problems' => ['Another long reason, this time from the remote, that needs more room as well.']]),
        $event(4, ['text' => "start\nTHE VERY END"]),
    ]]);
    foreach ([30, 46, 50, 80] as $width) {
        renderWidget($thread->widget(), $width, 12);
        $thread->scroll(CodedKeyEvent::new(KeyCode::End));
        expect(renderWidget($thread->widget(), $width, 12))->toContain('THE VERY END');
        $thread->scroll(CodedKeyEvent::new(KeyCode::Home));
    }
});

it('says that a choice is not saved when the .env cannot be written', function () {
    mkdir(config('aibus.home').'/.env');
    ($this->open)('table');
    ($this->press)(KeyCode::BackTab, KeyCode::Right);

    expect(($this->text)())->toContain('Not saved, only for now')->toContain('[Cards]');
});
