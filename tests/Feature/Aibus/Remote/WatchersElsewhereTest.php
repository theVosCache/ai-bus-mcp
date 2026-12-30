<?php

declare(strict_types=1);

use App\Aibus\Bus\BusRegistry;
use App\Aibus\Tui\AibusScreen;
use Illuminate\Support\Facades\Date;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use Tests\Support\ApiBackend;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Abms\Message;
use TheVosCache\McpSuite\Abms\MessageId;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\V1\MessageFormat;
use TheVosCache\McpSuite\Abms\Version;

/**
 * Who watches a remote bus from elsewhere, known only by the messages that come in from the relay.
 */
beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs', 'aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    $this->travelTo(Date::parse('2026-12-29 12:00:00', 'UTC'));
    $this->relay = new FakeRelay('matthijs', ['team']);
    app()->instance(FakeRelay::class, $this->relay);
    $this->api = new InProcessApi;
    $this->user = $this->api->connect('cli');
    $this->call = fn (string $method, array $params = []) => $this->api->handle($this->user, $method, $params);
    ($this->call)('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);

    // A message of someone else on the relay, posted this many minutes ago.
    $this->elsewhere = function (string $text, int $minutesAgo = 0, string $person = 'anna'): void {
        $this->relay->pushFromElsewhere('team', $text, $person);
        $this->relay->events['team'][array_key_last($this->relay->events['team'])]['created_at'] = now()->subMinutes($minutesAgo)->toIso8601String();
    };
    $this->fyi = (new MessageFormat)->render(new Message(MessageType::Fyi, project: 'webshop-api', tldr: 'Staging deploy on Thursday',
        signer: AgentId::parse('codex@anna'), id: new MessageId('FY-AAAAAA')));
    $this->watchers = function (): array {
        ($this->call)('bus.sync', ['bus' => 'team']);

        return collect(($this->call)('status')['watchers'])->where('bus', 'team')->values()->all();
    };
    $this->agents = fn (): array => array_column(($this->watchers)(), 'agent');
});

it('lists an agent of someone else from its JOINED until its LEFT', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna', 20);

    expect(($this->watchers)())->toBe([[
        'agent' => 'claude@anna', 'bus' => 'team', 'joined_at' => '2026-12-29 11:40:00', 'last_seen_at' => '2026-12-29 11:40:00', 'seen' => null, 'elsewhere' => true,
    ]])->and(collect(($this->call)('bus.list')['buses'])->firstWhere('name', 'team')['watching'])->toBe(['claude@anna']);

    ($this->elsewhere)('🤖 LEFT - claude@anna', 10);
    expect(($this->agents)())->toBe([]);

    ($this->elsewhere)('🤖 JOINED - claude@anna', 5);
    expect(($this->agents)())->toBe(['claude@anna']);
});

it('drops an agent after 2 hours without a message, and any message keeps it', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna', 180);
    ($this->elsewhere)('🤖 JOINED - codex@anna', 180);
    ($this->elsewhere)($this->fyi, 119);

    expect(($this->agents)())->toBe(['codex@anna'])
        ->and(($this->watchers)()[0])->toMatchArray(['joined_at' => '2026-12-29 09:00:00', 'last_seen_at' => '2026-12-29 10:01:00']);

    $this->travel(2)->minutes();
    expect(($this->agents)())->toBe([]);
});

it('does not list who posts without having joined', function () {
    ($this->elsewhere)($this->fyi);

    expect(($this->agents)())->toBe([]);
});

it('drops an agent that leaves a CHECK IN REQUEST unanswered for 15 minutes, until it joins again', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna', 30);
    ($this->watchers)();
    ($this->call)('message.post', ['bus' => 'team', 'type' => 'CHECK IN REQUEST', 'to' => 'claude@anna']);

    $this->travel(14)->minutes();
    expect(($this->agents)())->toBe(['claude@anna']);

    $this->travel(2)->minutes();
    expect(($this->agents)())->toBe([]);

    ($this->elsewhere)('🤖 JOINED - claude@anna');
    expect(($this->agents)())->toBe(['claude@anna']);
});

it('lists an agent that watches here once, as ours, and not from its own messages after it stopped', function () {
    $claude = $this->api->connect('mcp', 'claude');
    $this->api->handle($claude, 'watch', ['bus' => 'team']);
    ($this->elsewhere)('🤖 JOINED - claude@matthijs', 1, 'matthijs');

    expect(($this->watchers)())->toHaveCount(1)
        ->and(($this->watchers)()[0])->toMatchArray(['agent' => 'claude@matthijs', 'elsewhere' => false]);

    // A LEFT is for the agent id, also when the other laptop still watches; its next JOINED shows it again.
    $this->api->handle($claude, 'unwatch', ['bus' => 'team']);
    expect(($this->agents)())->toBe([]);

    ($this->elsewhere)('🤖 JOINED - claude@matthijs', 0, 'matthijs');
    expect(($this->watchers)())->toHaveCount(1)
        ->and(($this->watchers)()[0]['elsewhere'])->toBeTrue();
});

it('does not list our own agent from before the bus was added again', function (bool $online) {
    $claude = $this->api->connect('mcp', 'claude');
    $this->api->handle($claude, 'watch', ['bus' => 'team']);
    ($this->call)('bus.remove', ['name' => 'team']);
    ($this->call)('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);
    ($this->watchers)();
    $this->api->handle($claude, 'watch', ['bus' => 'team']);
    expect(collect(($this->call)('history', ['bus' => 'team'])['events'])->where('type', 'JOINED'))->not->toBeEmpty();

    // Offline the LEFT still waits to be sent.
    $this->relay->online = $online;
    $this->api->handle($claude, 'unwatch', ['bus' => 'team']);

    expect(collect(($this->call)('status')['watchers'])->where('bus', 'team')->all())->toBe([]);
})->with(['online' => true, 'offline' => false]);

it('does not hold a CHECK IN REQUEST that was not sent yet against an agent', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna', 30);
    ($this->watchers)();
    $this->relay->refuseAll = 'Not now.';
    ($this->call)('message.post', ['bus' => 'team', 'type' => 'CHECK IN REQUEST', 'to' => 'claude@anna']);

    $this->travel(20)->minutes();
    expect(($this->agents)())->toBe(['claude@anna']);

    // Sent now: the agent has 15 minutes from here.
    $this->relay->refuseAll = null;
    expect(($this->agents)())->toBe(['claude@anna'])
        ->and(end($this->relay->events['team'])['type'])->toBe('CHECK IN REQUEST');
    $this->travel(14)->minutes();
    expect(($this->agents)())->toBe(['claude@anna']);
    $this->travel(2)->minutes();
    expect(($this->agents)())->toBe([]);
});

it('lists our own agent as ours when its bus was removed and added again while it watched', function () {
    $claude = $this->api->connect('mcp', 'claude');
    $this->api->handle($claude, 'watch', ['bus' => 'team']);
    ($this->call)('bus.remove', ['name' => 'team']);
    ($this->call)('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);

    expect(array_column(($this->watchers)(), 'elsewhere', 'agent'))->toBe(['claude@matthijs' => false]);
});

it('forgets the others when the bus is local again', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna');
    expect(($this->agents)())->toBe(['claude@anna']);

    app(BusRegistry::class)->setRemote('team', null);
    expect(($this->call)('status')['watchers'])->toBe([]);
});

it('knows them on a bus on version 2 of the standard', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->watchers)();
    ($this->elsewhere)("🤖 JOINED - claude@anna\n\nABMS V2", 3);

    expect(($this->agents)())->toBe(['claude@anna']);
});

it('shows them on the Agents tab with their last message, and asks one to check in', function () {
    ($this->elsewhere)('🤖 JOINED - claude@anna', 20);
    ($this->watchers)();
    $screen = new AibusScreen(new ApiBackend($this->api));
    $screen->handle(CodedKeyEvent::new(KeyCode::Tab));
    $screen->handle(CodedKeyEvent::new(KeyCode::Tab));

    expect(renderWidget($screen->build(), 160))->toMatch('/claude@anna +team +20m ago/');

    $screen->handle(CharKeyEvent::new('k'));
    expect(end($this->relay->events['team']))->toMatchArray(['type' => 'CHECK IN REQUEST', 'addressed_to' => 'claude@anna']);
});
