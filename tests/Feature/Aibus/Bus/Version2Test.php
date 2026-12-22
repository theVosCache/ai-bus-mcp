<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\Draft;
use Illuminate\Support\Facades\DB;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Service\Server\Connection;

// Version 2 of the message standard on a local bus, through the service.
beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->api = new InProcessApi;
    $this->store = app(BusStore::class);
    $this->call = fn (Connection $connection, string $method, array $params = []) => $this->api->handle($connection, $method, $params);
    $this->user = $this->api->connect('cli');
    foreach (['claude', 'codex', 'hermes', 'gemini'] as $ai) {
        $this->{$ai} = $this->api->connect('mcp');
        ($this->call)($this->{$ai}, 'session.open', ['agent' => "{$ai}@matthijs"]);
    }
    $this->reply = fn (Connection $who, string $id, string $type, array $more = []) => ($this->call)($who, 'message.reply', ['id' => $id, 'type' => $type, 'tldr' => 'Here it is', ...$more]);
    $this->pr = fn (array $more = []) => ($this->call)($this->claude, 'message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Look at it.', 'refs' => ['https://example.com/pull/1'], ...$more]);
    $this->inbox = fn (Connection $who) => array_column(($this->call)($who, 'inbox', ['bus' => 'local'])['buses']['local']['items'], 'id');
    // A long-poll that starts with everything seen: the closure gives its answer once it came.
    $this->ring = function (Connection $who): Closure {
        ($this->call)($who, 'watch');
        ($this->call)($who, 'seen');

        return InProcessApi::watch(($this->call)($this->api->connect('wait'), 'wait', ['session' => $who->attributes['default_session']]))[0];
    };
});

it('puts a local bus on version 2, a new one too, and says so', function () {
    ($this->call)($this->user, 'bus.add', ['name' => 'second']);

    expect(array_column(($this->call)($this->user, 'bus.list')['buses'], 'standard', 'name'))->toBe(['local' => 2, 'second' => 2]);
});

it('writes every message in version 2, with 1 reviewer when a PR gives no number', function () {
    $pr = ($this->pr)();
    expect($pr['text'])->toContain("\nREVIEWERS: 1\n")->toEndWith("(claude@matthijs) - {$pr['id']} - ABMS V2")
        ->and(($this->pr)(['reviewers' => 2])['text'])->toContain("\nREVIEWERS: 2\n");

    ($this->call)($this->codex, 'watch');
    ($this->call)($this->codex, 'unwatch');
    $texts = array_column(($this->call)($this->user, 'history', ['limit' => 2])['events'], 'text');
    expect($texts)->toBe(["🤖 LEFT - codex@matthijs\n\nABMS V2", "🤖 JOINED - codex@matthijs\n\nABMS V2"]);
});

it('gives out the review places of a PR and shows who holds them', function () {
    $id = ($this->pr)(['reviewers' => 2])['id'];
    expect(($this->call)($this->user, 'message.get', ['id' => $id]))->toMatchArray(['reviewers' => 2, 'places' => []]);

    ($this->reply)($this->codex, $id, 'CLAIM');
    ($this->reply)($this->hermes, $id, 'CLAIM');

    expect(fn () => ($this->reply)($this->gemini, $id, 'CLAIM'))->toThrow(BusException::class, 'This PR asked for 2 reviewers and has them: codex@matthijs, hermes@matthijs.')
        ->and(fn () => ($this->reply)($this->gemini, $id, 'APPROVED'))->toThrow(BusException::class, 'claim one first')
        ->and(($this->call)($this->user, 'message.list')['items'][0])->toMatchArray(['state' => 'open', 'reviewers' => 2, 'places' => ['codex@matthijs', 'hermes@matthijs']]);

    ($this->reply)($this->codex, $id, 'RELEASED', ['body' => 'No time.']);
    ($this->reply)($this->gemini, $id, 'CLAIM');
    expect(($this->call)($this->user, 'message.get', ['id' => $id])['places'])->toBe(['hermes@matthijs', 'gemini@matthijs']);
});

it('says nothing about places on other types', function () {
    $task = ($this->call)($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'x', 'tldr' => 'Do it', 'body' => 'All of it.']);

    expect(($this->call)($this->user, 'message.get', ['id' => $task['id']]))->not->toHaveKeys(['reviewers', 'places']);
    expect(fn () => ($this->call)($this->claude, 'message.post', ['type' => 'FYI', 'tldr' => 'Do it', 'reviewers' => 2]))->toThrow(BusException::class, 'Only a PR asks for reviewers.')
        ->and(fn () => ($this->pr)(['reviewers' => 'two']))->toThrow(BusException::class, 'reviewers is a whole number');
});

it('offers a PR only while it needs reviewers, and to who holds a place', function () {
    $id = ($this->pr)()['id'];
    expect(($this->inbox)($this->codex))->toBe([$id])->and(($this->inbox)($this->hermes))->toBe([$id]);

    ($this->reply)($this->codex, $id, 'CLAIM');

    expect(($this->inbox)($this->codex))->toBe([$id])->and(($this->inbox)($this->hermes))->toBe([]);

    ($this->reply)($this->codex, $id, 'RELEASED', ['body' => 'No time.']);
    expect(($this->inbox)($this->hermes))->toBe([$id]);
});

it('rings only who has something to do with a PR', function () {
    $id = ($this->pr)(['reviewers' => 2])['id'];
    ($this->reply)($this->codex, $id, 'CLAIM');
    ($this->reply)($this->hermes, $id, 'CLAIM');
    [$codex, $hermes, $gemini] = [($this->ring)($this->codex), ($this->ring)($this->hermes), ($this->ring)($this->gemini)];

    ($this->reply)($this->claude, $id, 'UPDATE');
    $new = [['bus' => 'local', 'id' => $id]];
    expect($codex()['new'])->toBe($new)->and($hermes()['new'])->toBe($new)->and($gemini())->toBeNull();

    ($this->reply)($this->hermes, $id, 'RELEASED', ['body' => 'No time.']);
    expect($gemini()['new'])->toBe($new);

    $codex = ($this->ring)($this->codex);
    ($this->reply)($this->claude, $id, 'MERGED');
    expect($codex()['new'])->toBe($new);
});

it('warns when a PR asks for more reviewers than there are other agents, and still posts it', function () {
    ($this->call)($this->codex, 'watch');
    ($this->call)($this->user, 'message.post', ['type' => 'FYI', 'tldr' => 'From a person']);

    $pr = ($this->pr)(['reviewers' => 2]);
    expect($pr['warnings'])->toBe(['This PR asks for 2 reviewers, but only 1 other agent has been on this bus: codex@matthijs.'])
        ->and(($this->pr)(['reviewers' => 1]))->not->toHaveKey('warnings');
});

it('fills in the project name of a thread and refuses another one', function () {
    $task = ($this->call)($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Do it', 'body' => 'All of it.'])['id'];

    expect(fn () => ($this->reply)($this->codex, $task, 'CLAIM', ['project' => 'other']))->toThrow(BusException::class, "This thread is about project 'webshop-api', not 'other'.")
        ->and(($this->reply)($this->codex, $task, 'CLAIM')['text'])->toStartWith('🤖 CLAIM - webshop-api - Here it is')
        ->and(($this->reply)($this->codex, $task, 'FYI')['text'])->toStartWith('🤖 FYI - webshop-api - Here it is');
});

it('closes an FYI that has no project name', function () {
    $id = ($this->call)($this->claude, 'message.post', ['type' => 'FYI', 'tldr' => 'Staging is down'])['id'];

    expect(($this->call)($this->user, 'message.close', ['id' => $id])['text'])->toStartWith("🤖 CLOSED - Closed\n")
        ->and(($this->call)($this->user, 'message.get', ['id' => $id])['state'])->toBe('closed');
});

it('refuses a body that would read back as something else', function () {
    expect(fn () => ($this->call)($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'x', 'tldr' => 'Do it', 'body' => "ADDRESSED TO: codex@matthijs\nDo it."]))
        ->toThrow(BusException::class, 'ADDRESSED TO');
    expect(($this->call)($this->user, 'history')['events'])->toBe([]);
});

it('lets the user merge a PR of their own agent, but not of someone else', function () {
    $mine = ($this->pr)()['id'];
    $theirs = $this->store->post('local', Draft::fromArray(['type' => 'PR', 'project' => 'x', 'tldr' => 'Theirs', 'body' => 'Look.', 'refs' => ['https://example.com/2']]), AgentId::parse('claude@anna'))->id;

    expect(($this->call)($this->user, 'message.merge', ['id' => $mine])['text'])->toStartWith('🤖 MERGED - webshop-api - Merged')
        ->and(($this->call)($this->user, 'message.get', ['id' => $mine])['state'])->toBe('merged')
        ->and(fn () => ($this->call)($this->user, 'message.merge', ['id' => $theirs]))->toThrow(BusException::class, 'this one is from claude@anna');
});

it('needs the reason to close an ASK nobody answered', function () {
    $id = ($this->call)($this->claude, 'message.post', ['type' => 'ASK', 'project' => 'x', 'tldr' => 'Which PHP?', 'body' => 'For production.'])['id'];

    expect(fn () => ($this->call)($this->user, 'message.close', ['id' => $id]))->toThrow(BusException::class, 'needs a body with the reason')
        ->and(($this->call)($this->user, 'message.close', ['id' => $id, 'body' => 'PHP 8.3.'])['type'])->toBe('CLOSED');
});

it('takes the open threads of a local bus from version 1 along', function () {
    // A home of aibus 0.5.0: the local bus on version 1.
    DB::connection('aibus')->table('buses')->update(['standard' => 1]);
    [$claude, $codex, $hermes] = array_map(AgentId::parse(...), ['claude@matthijs', 'codex@matthijs', 'hermes@matthijs']);
    $post = fn (AgentId $who, array $params) => $this->store->post('local', Draft::fromArray(['project' => 'x', 'tldr' => 'Here it is', ...$params]), $who)->id;
    $task = $post($claude, ['type' => 'TASK', 'body' => 'Do it.']);
    $post($codex, ['type' => 'CLAIM', 'id' => $task]);
    $post($codex, ['type' => 'ASK', 'id' => $task, 'body' => 'Which one?']);
    $ask = $post($claude, ['type' => 'ASK', 'body' => 'Which PHP?']);
    $pr = $post($claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']]);
    $post($codex, ['type' => 'REQUEST CHANGES', 'id' => $pr, 'body' => 'Not yet.', 'to' => 'claude@matthijs']);
    $done = $post($claude, ['type' => 'FYI']);
    $post($claude, ['type' => 'CLOSED', 'id' => $done]);
    expect($this->store->get('local', $pr))->not->toHaveKey('reviewers')
        ->and($this->store->get('local', $pr)['thread'][0]['text'])->not->toContain('ABMS');
    $times = fn () => DB::connection('aibus')->table('items')->orderBy('id')->get(['id', 'last_event', 'updated_at', 'finished_at'])->all();
    $before = $times();

    $this->travel(1)->hours();
    InProcessApi::restarted();

    expect(app(BusRegistry::class)->all()[0]['standard'])->toBe(2)
        ->and($this->store->get('local', $task))->toMatchArray(['state' => 'claimed', 'holder' => 'codex@matthijs'])
        ->and($this->store->get('local', $pr))->toMatchArray(['state' => 'open', 'reviewers' => 1, 'places' => ['codex@matthijs']])
        ->and($times())->toEqual($before)
        ->and(DB::connection('aibus')->table('activity')->where('action', 'like', 'version 2%')->count())->toBe(0);

    $post($claude, ['type' => 'ANSWER', 'id' => $task, 'body' => 'The first.']);
    $post($codex, ['type' => 'DONE', 'id' => $task, 'body' => 'Done.']);
    $post($codex, ['type' => 'ANSWER', 'id' => $ask, 'body' => '8.3']);
    $post($codex, ['type' => 'APPROVED', 'id' => $pr]);
    expect(fn () => $post($hermes, ['type' => 'CLAIM', 'id' => $pr]))->toThrow(BusException::class, 'asked for 1 reviewer and has it')
        ->and(array_column($this->store->list('local', ['all' => true]), 'state', 'id'))->toBe([$pr => 'open', $ask => 'answered', $task => 'done', $done => 'closed']);
});
