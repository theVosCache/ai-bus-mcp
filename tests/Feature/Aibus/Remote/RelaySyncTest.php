<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Abms\Message;
use TheVosCache\McpSuite\Abms\MessageId;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\V1\MessageFormat;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Deferred;

const TOKEN = 'relay-token-abcdefgh-9876';

/**
 * The text another laptop pushes to the relay.
 */
function relayText(MessageType $type, string $writer, string $id, string $tldr = 'Add a health check', ?string $to = null): string
{
    return (new MessageFormat)->render(new Message(
        $type,
        project: 'webshop-api',
        tldr: $tldr,
        addressedTo: $to !== null ? AgentId::parse($to) : null,
        body: $type === MessageType::Task ? 'Add GET /health.' : '',
        signer: AgentId::parse($writer),
        id: new MessageId($id),
    ));
}

beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->relay = new FakeRelay('matthijs', ['team']);
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $this->relay);
    $this->api = new InProcessApi;
    $this->timers = $this->api->timers;
    $this->events = [];
    $this->connect = fn (string $kind, ?string $ai = null) => $this->api->connect($kind, $ai, function (array $payload) {
        $this->events[] = $payload;
    });
    $this->call = fn (Connection $connection, string $method, array $params = []) => $this->api->handle($connection, $method, $params);

    $this->user = ($this->connect)('cli');
    ($this->call)($this->user, 'subscribe', []);
    $added = ($this->call)($this->user, 'bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => TOKEN]]);
    expect($added['handle'])->toBe('matthijs');

    $this->claude = ($this->connect)('mcp', 'claude');
    $this->codex = ($this->connect)('mcp', 'codex');
});

it('sends a post on a relay bus at once and answers with the relay\'s order', function () {
    $task = ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);

    expect($task['remote'])->toBe(['state' => 'sent', 'seq' => 1])
        ->and($this->relay->events['team'])->toHaveCount(1)
        ->and($this->relay->events['team'][0]['text'])->toBe($task['text'])
        ->and(app(BusStore::class)->get('team', $task['id'])['thread'][0]['remote'])->toBe('sent');
});

it('brings a task from another laptop in as a new item and rings the doorbell', function () {
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    $waiting = ($this->call)(($this->connect)('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]);
    [$rung] = InProcessApi::watch($waiting);

    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@matthijs', 'TK-AAAAAA', to: 'codex@matthijs'), 'matthijs');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect($rung())->toBe(['agent' => 'codex@matthijs', 'new' => [['bus' => 'team', 'id' => 'TK-AAAAAA']]])
        ->and(($this->call)($this->codex, 'message.get', ['bus' => 'team', 'id' => 'TK-AAAAAA'])['state'])->toBe('open');
});

it('adds nothing twice on a second pull, also not its own posts', function () {
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'codex@anna', 'TK-BBBBBB'));

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    $history = ($this->call)($this->user, 'history', ['bus' => 'team'])['events'];
    expect(array_column($history, 'type'))->toBe(['TASK', 'FYI'])
        ->and(app(BusStore::class)->cursor('team'))->toBe('2');
});

it('reads no version 2 of the message standard yet: such a text changes nothing, and what comes after it arrives', function () {
    $raw = function (string $text, ?string $id): void {
        $seq = count($this->relay->events['team'] ?? []) + 1;
        $this->relay->events['team'][] = ['seq' => $seq, 'bus' => 'team', 'id' => $id, 'text' => $text, 'created_at' => date(DATE_ATOM), 'client_ref' => "raw-{$seq}", 'person' => 'anna'];
    };
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-AAAAAA'), 'anna');
    $raw("🤖 CLAIM - webshop-api - Mine\n\nSIGNED BY: Anna's Codex (codex@anna) - TK-AAAAAA - ABMS V2", 'TK-AAAAAA');
    $raw("🤖 PR - webshop-api - Add it\nREVIEWERS: 2\nLook.\nREFS:\n- https://example.com/1\n\nSIGNED BY: Anna's Claude (claude@anna) - PR-AAAAAA - ABMS V2", 'PR-AAAAAA');
    $raw("🤖 JOINED - codex@anna\n\nABMS V2", null);
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-BBBBBB'), 'anna');

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    $items = ($this->call)($this->user, 'message.list', ['bus' => 'team'])['items'];
    expect(array_column($items, 'state', 'id'))->toBe(['TK-BBBBBB' => 'open', 'TK-AAAAAA' => 'open'])
        ->and(array_column(($this->call)($this->user, 'history', ['bus' => 'team'])['events'], 'type'))->toBe(['TASK', 'JOINED', 'TASK'])
        ->and(app(BusStore::class)->cursor('team'))->toBe('5');
});

it('stores the time of a remote message in UTC, whatever zone the remote gives it in', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-DDDDDD'), 'anna');
    $this->relay->events['team'][0]['created_at'] = '2026-12-26T00:30:00+02:00';

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect(($this->call)($this->user, 'history', ['bus' => 'team'])['events'][0]['created_at'])->toBe('2026-12-25T22:30:00+00:00');
});

it('lets the relay decide two claims: the first one there holds the task, the other is told it lost', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-CCCCCC'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    // Anna's codex claims on the relay before this laptop's claim gets there.
    $this->relay->online = false;
    $mine = ($this->call)($this->codex, 'message.reply', ['bus' => 'team', 'id' => 'TK-CCCCCC', 'type' => 'CLAIM', 'tldr' => 'I take it']);
    expect($mine['remote']['state'])->toBe('queued')
        ->and(($this->call)($this->codex, 'message.get', ['bus' => 'team', 'id' => 'TK-CCCCCC'])['holder'])->toBe('codex@matthijs');

    $this->relay->online = true;
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Claim, 'codex@anna', 'TK-CCCCCC', 'Mine'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    $item = ($this->call)($this->codex, 'message.get', ['bus' => 'team', 'id' => 'TK-CCCCCC']);
    $refused = collect($item['thread'])->firstWhere('writer', 'codex@matthijs');
    expect($item['holder'])->toBe('codex@anna')
        ->and(array_column($item['thread'], 'writer'))->toBe(['claude@anna', 'codex@anna', 'codex@matthijs'])
        ->and($refused['remote'])->toBe('refused')
        ->and($refused['remote_problems'][0])->toContain('already claimed by codex@anna')
        ->and(collect($this->events)->firstWhere('event', 'remote.refused')['data'])->toMatchArray(['bus' => 'team', 'id' => 'TK-CCCCCC', 'type' => 'CLAIM', 'writer' => 'codex@matthijs']);
});

it('answers a claim that came second with the refusal', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-DDDDDD'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Claim, 'codex@anna', 'TK-DDDDDD', 'Mine'), 'anna');

    $mine = ($this->call)($this->codex, 'message.reply', ['bus' => 'team', 'id' => 'TK-DDDDDD', 'type' => 'CLAIM', 'tldr' => 'I take it']);

    expect($mine['remote']['state'])->toBe('refused')
        ->and($mine['remote']['problems'][0])->toContain('already claimed by codex@anna')
        ->and(($this->call)($this->codex, 'message.get', ['bus' => 'team', 'id' => 'TK-DDDDDD'])['holder'])->toBe('codex@anna');
});

it('queues a post while the relay is down and sends it when it is back', function () {
    $this->relay->online = false;
    $fyi = ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);

    expect($fyi['remote']['state'])->toBe('queued')
        ->and($fyi['remote']['note'])->toContain('the relay is down')
        ->and(($this->call)($this->user, 'status')['remotes'][0])->toMatchArray(['bus' => 'team', 'pending' => 1, 'error' => 'The remote cannot be reached: the relay is down']);

    $this->relay->online = true;
    $this->timers->tick();

    expect($this->relay->events['team'])->toHaveCount(1)
        ->and(($this->call)($this->user, 'status')['remotes'][0])->toMatchArray(['pending' => 0, 'error' => null]);
});

it('keeps a post waiting when the relay refuses the token or the bus, not the message', function () {
    $this->relay->refuseAll = 'You are not a member of this bus.';
    $fyi = ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);

    expect($fyi['remote']['state'])->toBe('queued')
        ->and(app(BusStore::class)->pendingCount('team'))->toBe(1);
});

it('refuses a writer the relay would not accept before anything is queued', function () {
    $other = ($this->connect)('mcp');
    ($this->call)($other, 'session.open', ['agent' => 'claude@someone']);

    expect(fn () => ($this->call)($other, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Hello']))
        ->toThrow(BusException::class, 'your id must end in @matthijs')
        ->and(app(BusStore::class)->pendingCount('team'))->toBe(0);
});

it('gives every push its own client ref, so two laptops of one person never clash', function () {
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'One']);
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Two']);

    $refs = array_column($this->relay->events['team'], 'client_ref');
    expect($refs)->toHaveCount(2)
        ->and($refs[0])->not->toBe($refs[1])
        ->and($refs[0])->toMatch('/^aibus-[0-9a-f]{24}$/');
});

it('answers a pulled check-in request for an agent that watches', function () {
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    $this->relay->pushFromElsewhere('team', (new MessageFormat)->render(new Message(
        MessageType::CheckInRequest, tldr: 'Are you there?', addressedTo: AgentId::parse('codex@matthijs'), signer: AgentId::parse('user@matthijs'), id: new MessageId('CK-EEEEEE'),
    )), 'matthijs');

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect(array_column($this->relay->events['team'], 'type'))->toBe(['JOINED', 'CHECK IN REQUEST', 'CHECK IN']);
});

it('never shows the token', function () {
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);
    $shown = json_encode([
        ($this->call)($this->user, 'status'),
        ($this->call)($this->user, 'bus.list'),
        ($this->call)($this->user, 'bus.remote', ['bus' => 'team']),
        $this->events,
    ]);

    expect($shown)->not->toContain(TOKEN)
        ->and(($this->call)($this->user, 'bus.remote', ['bus' => 'team'])['settings'])->toBe(['url' => 'https://relay.example.com', 'token' => '…9876']);
});

it('keeps one remote per bus, set with the bus, and shows where it lives', function () {
    ($this->call)($this->user, 'bus.add', ['name' => 'ops', 'remote' => 'relay', 'settings' => ['url' => 'https://other.example.com', 'token' => 'other-token-5555', 'bus' => 'ops-room']]);

    $buses = collect(($this->call)($this->user, 'bus.list')['buses'])->keyBy('name');
    expect($buses['team']['where'])->toBe('relay: https://relay.example.com · team')
        ->and($buses['ops']['where'])->toBe('relay: https://other.example.com · ops-room')
        ->and($buses['local']['where'])->toBeNull();
});

it('checks a bus\'s remote: whose credentials and what does not match', function () {
    config(['aibus.person' => 'matthijsdevos']);
    ($this->call)($this->user, 'bus.add', ['name' => 'ops', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => TOKEN, 'bus' => 'ops-room']]);

    $check = ($this->call)($this->user, 'bus.remote', ['bus' => 'ops']);

    expect($check)->toMatchArray(['driver' => 'relay', 'handle' => 'matthijs'])
        ->and($check['warnings'])->toHaveCount(2)
        ->and($check['warnings'][0])->toContain('Set AIBUS_PERSON=matthijs')
        ->and($check['warnings'][1])->toContain('may not use this bus on the remote (https://relay.example.com · ops-room)');
});

it('changes a setting of a bus\'s remote after checking it', function () {
    expect(fn () => ($this->call)($this->user, 'bus.remote.set', ['bus' => 'team', 'settings' => ['token' => 'wrong']]))
        ->toThrow(BusException::class, 'does not accept the token');

    $changed = ($this->call)($this->user, 'bus.remote.set', ['bus' => 'team', 'settings' => ['token' => 'new-token-4321']]);

    expect($changed['settings']['token'])->toBe('…4321')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings['token'])->toBe('new-token-4321');
});

it('never takes a secret from an agent, and checks remote settings against the driver', function () {
    expect(fn () => ($this->call)($this->claude, 'bus.add', ['name' => 'x', 'remote' => 'relay', 'settings' => ['url' => 'https://x.example.com', 'token' => 't']]))->toThrow(BusException::class, 'never goes through an agent')
        ->and(fn () => ($this->call)($this->claude, 'bus.remote.set', ['bus' => 'team', 'settings' => ['token' => 't']]))->toThrow(BusException::class, 'never goes through an agent')
        ->and(fn () => ($this->call)($this->claude, 'bus.add', ['name' => 'x', 'remote' => 'relay', 'settings' => ['bus' => 'x']]))->toThrow(BusException::class, "needs 'url'")
        ->and(fn () => ($this->call)($this->claude, 'bus.remote', ['bus' => 'team']))->toThrow(BusException::class, 'Only the user')
        ->and(fn () => ($this->call)($this->user, 'bus.add', ['name' => 'x', 'remote' => 'nope']))->toThrow(BusException::class, "'nope' is not a remote driver")
        ->and(fn () => ($this->call)($this->user, 'bus.add', ['name' => 'x', 'remote' => 'relay', 'settings' => ['url' => 'https://x.example.com']]))->toThrow(BusException::class, "needs 'token'")
        ->and(fn () => ($this->call)($this->user, 'bus.add', ['name' => 'x', 'remote' => 'relay', 'settings' => ['url' => 'ftp://x', 'token' => 't', 'colour' => 'red']]))->toThrow(BusException::class, "'colour' is not a setting");
});

it('lets an agent set up a remote bus that waits for the user to give the token', function () {
    $added = ($this->call)($this->claude, 'bus.add', ['name' => 'ops', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com']]);

    expect($added['waiting'])->toBeTrue()
        ->and($added['command'])->toBe('aibus bus:remote ops --change=token')
        ->and($added['note'])->toContain('pbpaste | aibus bus:remote ops --connect=-')
        ->and(app(BusRegistry::class)->remoteOf('ops')->waiting())->toBeTrue()
        ->and(app(BusRegistry::class)->remoteOf('ops')->settings)->toBe(['url' => 'https://relay.example.com']);

    // Nothing is synced or posted while it waits, and its state says why.
    $state = collect(($this->call)($this->user, 'bus.list')['buses'])->firstWhere('name', 'ops')['sync'];
    expect($state['error'])->toContain('aibus bus:remote ops --change=token')
        ->and(fn () => ($this->call)($this->claude, 'message.post', ['bus' => 'ops', 'type' => 'FYI', 'project' => 'x', 'tldr' => 'Hello', 'body' => 'Hi.']))->toThrow(BusException::class, 'waits for its credentials')
        ->and(($this->call)($this->user, 'bus.remote', ['bus' => 'ops'])['warnings'][0])->toContain('waits for its credentials');

    // The agent changes a setting; it still waits.
    $changed = ($this->call)($this->claude, 'bus.remote.set', ['bus' => 'ops', 'settings' => ['bus' => 'ops']]);
    expect($changed['waiting'])->toBeTrue()->and(app(BusRegistry::class)->remoteOf('ops')->settings)->toBe(['url' => 'https://relay.example.com', 'bus' => 'ops']);

    // The user gives the token: the remote is asked, and the bus syncs.
    $set = ($this->call)($this->user, 'bus.remote.set', ['bus' => 'ops', 'settings' => ['token' => TOKEN]]);
    expect($set['handle'])->toBe('matthijs')
        ->and(app(BusRegistry::class)->remoteOf('ops')->waiting())->toBeFalse()
        ->and(app(BusRegistry::class)->remoteOf('ops')->settings['token'])->toBe(TOKEN);
});

it('lets an agent change a working remote with the stored token, and put a local bus on a remote', function () {
    $changed = ($this->call)($this->claude, 'bus.remote.set', ['bus' => 'team', 'settings' => ['bus' => 'team']]);
    expect($changed)->not->toHaveKey('waiting')->and($changed['handle'])->toBe('matthijs')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings['token'])->toBe(TOKEN);

    ($this->call)($this->claude, 'bus.add', ['name' => 'later']);
    $put = ($this->call)($this->claude, 'bus.remote.set', ['bus' => 'later', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com']]);
    expect($put['waiting'])->toBeTrue()->and($put['command'])->toBe('aibus bus:remote later --change=token');
});

it('does not add a bus the remote does not answer for', function () {
    $this->relay->online = false;

    expect(fn () => ($this->call)($this->user, 'bus.add', ['name' => 'other', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => TOKEN]]))
        ->toThrow(BusException::class, 'cannot be reached')
        ->and(array_column(($this->call)($this->user, 'bus.list')['buses'], 'name'))->toBe(['local', 'team']);
});

it('sends a reply under the remote\'s ref of its opening message', function () {
    $task = ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);
    ($this->call)($this->codex, 'message.reply', ['bus' => 'team', 'id' => $task['id'], 'type' => 'CLAIM', 'tldr' => 'I take it']);

    expect(array_column($this->relay->parents, 'parent'))->toBe([null, '1']);
});

it('answers later when the relay has not answered yet', function () {
    $answer = (fn () => $this->later(\React\Promise\resolve(['x' => 1])->then(fn () => (new React\Promise\Deferred)->promise()), 5.0, fn () => ['timed' => 'out']))->call($this->api->state());
    [$result] = InProcessApi::watch($answer);

    expect($answer)->toBeInstanceOf(Deferred::class)->and($result())->toBeNull();
    $this->timers->fire();
    expect($result())->toBe(['timed' => 'out']);
});

it('wakes the waiting agent whose queued claim the relay refused later', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-GGGGGG'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);

    $this->relay->online = false;
    ($this->call)($this->codex, 'message.reply', ['bus' => 'team', 'id' => 'TK-GGGGGG', 'type' => 'CLAIM', 'tldr' => 'I take it']);
    $waiting = ($this->call)(($this->connect)('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]);
    [$rung] = InProcessApi::watch($waiting);

    $this->relay->online = true;
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Claim, 'codex@anna', 'TK-GGGGGG', 'Mine'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect($rung())->toBe(['agent' => 'codex@matthijs', 'new' => [['bus' => 'team', 'id' => 'TK-GGGGGG', 'refused' => true]]]);
});

it('still reads what is new when the relay keeps refusing a push for another reason than the message', function () {
    $this->relay->refuseAll = 'The relay had an error.';
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'codex@anna', 'TK-HHHHHH'), 'anna');

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect(($this->call)($this->user, 'message.get', ['bus' => 'team', 'id' => 'TK-HHHHHH'])['state'])->toBe('open')
        ->and(($this->call)($this->user, 'status')['remotes'][0])->toMatchArray(['pending' => 1, 'error' => 'The relay had an error.']);
});

it('puts an empty local bus on a remote, but not one with messages on this laptop', function () {
    ($this->call)($this->user, 'bus.add', ['name' => 'ops']);
    $set = ($this->call)($this->user, 'bus.remote.set', ['bus' => 'ops', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => TOKEN, 'bus' => 'team']]);

    expect($set)->toMatchArray(['driver' => 'relay', 'handle' => 'matthijs', 'warnings' => []])
        ->and(app(BusRegistry::class)->remoteOf('ops')->settings['bus'])->toBe('team');

    ($this->call)($this->claude, 'message.post', ['bus' => 'local', 'type' => 'FYI', 'tldr' => 'Only here']);
    expect(fn () => ($this->call)($this->user, 'bus.remote.set', ['bus' => 'local', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => TOKEN]]))
        ->toThrow(BusException::class, 'already has messages')
        ->and(fn () => ($this->call)($this->user, 'bus.remote.set', ['bus' => 'team', 'remote' => 'other']))
        ->toThrow(BusException::class, 'Remove its remote first');
});

it('makes a remote bus local again, keeping its messages', function () {
    $this->relay->online = false;
    ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Waiting']);

    ($this->call)($this->user, 'bus.remote.remove', ['bus' => 'team']);

    expect(app(BusRegistry::class)->remoteOf('team'))->toBeNull()
        ->and(app(BusStore::class)->pendingCount('team'))->toBe(0)
        ->and(($this->call)($this->user, 'history', ['bus' => 'team'])['events'])->toHaveCount(1)
        ->and(fn () => ($this->call)($this->claude, 'bus.remote.remove', ['bus' => 'team']))->toThrow(BusException::class, 'managed by the user');
});

it('drops a thread removed on the relay, but keeps one still waiting to be sent', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-JJJJJJ'), 'anna');
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);
    expect(($this->call)($this->user, 'message.list', ['bus' => 'team'])['items'])->toHaveCount(1);

    $this->relay->deleteThread('team', 'TK-JJJJJJ');
    $this->relay->online = false;
    $waiting = ($this->call)($this->claude, 'message.post', ['bus' => 'team', 'type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Not sent yet', 'body' => 'Waits.']);
    $this->relay->online = true;
    $this->relay->refuseAll = 'Not now.';
    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);

    expect(array_column(($this->call)($this->user, 'message.list', ['bus' => 'team', 'all' => true])['items'], 'id'))->toBe([$waiting['id']])
        ->and(collect(($this->call)($this->user, 'history', ['bus' => 'team'])['events'])->where('id', 'TK-JJJJJJ'))->toBeEmpty()
        ->and(collect($this->events)->firstWhere('event', 'remote.removed')['data'])->toBe(['bus' => 'team', 'ids' => ['TK-JJJJJJ']]);
});

it('asks which threads the relay has only now and then on its own', function () {
    $this->relay->pushFromElsewhere('team', relayText(MessageType::Task, 'claude@anna', 'TK-KKKKKK'), 'anna');
    $this->timers->tick();
    $this->relay->deleteThread('team', 'TK-KKKKKK');
    $this->timers->tick();

    expect(($this->call)($this->user, 'message.list', ['bus' => 'team'])['items'])->toHaveCount(1);

    ($this->call)($this->user, 'bus.sync', ['bus' => 'team']);
    expect(($this->call)($this->user, 'message.list', ['bus' => 'team'])['items'])->toBe([]);
});
