<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\Version;
use TheVosCache\McpSuite\Service\Server\Connection;

// Version 2 of the message standard on a bus that lives on a remote.
beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->relay = new FakeRelay('matthijs', ['team']);
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $this->relay);
    $this->api = new InProcessApi;
    $this->store = app(BusStore::class);
    $this->events = [];
    $this->call = fn (Connection $connection, string $method, array $params = []) => $this->api->handle($connection, $method, $params);
    $this->user = $this->api->connect('cli', null, function (array $payload) {
        $this->events[] = $payload;
    });
    ($this->call)($this->user, 'subscribe');
    $this->add = fn () => ($this->call)($this->user, 'bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'relay-token-abcdefgh-9876']]);
    $this->claude = $this->api->connect('mcp', 'claude');
    $this->codex = $this->api->connect('mcp', 'codex');
    $this->sync = fn () => ($this->call)($this->user, 'bus.sync', ['bus' => 'team'])['remotes'][0];
    $this->standard = fn () => app(BusRegistry::class)->standard('team');
    $this->get = fn (string $id) => ($this->call)($this->user, 'message.get', ['bus' => 'team', 'id' => $id]);
    $this->post = fn (Connection $who, array $params) => ($this->call)($who, isset($params['id']) ? 'message.reply' : 'message.post', ['bus' => 'team', 'project' => 'x', 'tldr' => 'Here it is', ...$params]);
    // A text from another laptop, as the relay (or a remote without rules) holds it.
    $this->raw = fn (string $text, bool $v2 = true) => $this->relay->raw('team', $text.($v2 ? ' - ABMS V2' : ''));
    $this->sign = fn (string $who, string $id) => "\n\nSIGNED BY: Someone ({$who}) - {$id}";
});

it('writes version 1 on a relay bus that is on version 1, by the rules of version 1', function () {
    ($this->add)();
    $pr = ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']]);
    $approved = ($this->post)($this->codex, ['type' => 'APPROVED', 'id' => $pr['id']]);

    expect(($this->standard)())->toBe(Version::V1)
        ->and($pr['text'])->not->toContain('REVIEWERS')->not->toContain('ABMS')
        ->and($approved['remote']['state'])->toBe('sent')
        ->and(($this->get)($pr['id']))->not->toHaveKeys(['reviewers', 'places'])
        ->and(fn () => ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1'], 'reviewers' => 2]))
        ->toThrow(BusException::class, 'is on version 1 of the message standard');
});

it('stays on version 1 when the relay does not say a version', function () {
    $this->relay->tellsStandard = false;
    ($this->add)();
    ($this->sync)();

    expect(($this->standard)())->toBe(Version::V1)
        ->and(($this->post)($this->claude, ['type' => 'FYI'])['remote']['state'])->toBe('sent');
});

it('follows a relay bus that is on version 2', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();

    expect(($this->standard)())->toBe(Version::V2)
        ->and(($this->post)($this->claude, ['type' => 'FYI'])['text'])->toEndWith(' - ABMS V2')
        ->and($this->relay->events['team'])->toHaveCount(1);
});

it('moves with its relay bus: open threads go on, and the clients hear of it', function () {
    ($this->add)();
    $pr = ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']])['id'];
    ($this->post)($this->codex, ['type' => 'APPROVED', 'id' => $pr]);

    $this->relay->standard['team'] = Version::V2;
    ($this->sync)();

    expect(($this->get)($pr))->toMatchArray(['reviewers' => 1, 'places' => ['codex@matthijs']])
        ->and(collect($this->events)->firstWhere('event', 'remote.version')['data'])->toBe(['bus' => 'team', 'standard' => 2])
        ->and(($this->post)($this->claude, ['type' => 'MERGED', 'id' => $pr])['remote']['state'])->toBe('sent');
});

it('sends what waited in version 1 again in version 2, once', function () {
    ($this->add)();
    $this->relay->online = false;
    $task = ($this->post)($this->claude, ['type' => 'TASK', 'body' => 'Do it.']);
    $pr = ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']]);
    expect($task['text'])->not->toContain('ABMS')->and($pr['remote']['state'])->toBe('queued');
    $this->relay->online = true;
    $this->relay->standard['team'] = Version::V2;

    $state = ($this->sync)();
    ($this->sync)();

    $texts = array_column($this->relay->events['team'], 'text');
    expect($state)->toMatchArray(['pending' => 0, 'error' => null])
        ->and($texts)->toHaveCount(2)
        ->and($texts[0])->toEndWith("{$task['id']} - ABMS V2")
        ->and($texts[1])->toContain('REVIEWERS: 1')
        ->and(array_column(($this->get)($pr['id'])['thread'], 'text'))->toBe([$texts[1]]);
});

it('refuses what waited and version 2 does not allow, and wakes its writer', function () {
    ($this->add)();
    $this->relay->pushFromElsewhere('team', "🤖 PR - x - Add it\nLook.\nREFS:\n- https://example.com/1".($this->sign)('claude@anna', 'PR-AAAAAA'));
    ($this->sync)();
    $this->relay->online = false;
    $approved = ($this->post)($this->codex, ['type' => 'APPROVED', 'id' => 'PR-AAAAAA']);
    expect($approved['remote']['state'])->toBe('queued');
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    ($this->call)($this->codex, 'seen', ['bus' => 'team']);
    [$rung] = InProcessApi::watch(($this->call)($this->api->connect('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]));

    $this->relay->online = true;
    $this->relay->standard['team'] = Version::V2;
    ($this->sync)();

    $event = collect(($this->get)('PR-AAAAAA')['thread'])->firstWhere('type', 'APPROVED');
    expect($event['remote'])->toBe('refused')
        ->and($event['remote_problems'][0])->toContain('claim one first')
        ->and($rung()['new'])->toBe([['bus' => 'team', 'id' => 'PR-AAAAAA', 'refused' => true]])
        ->and(($this->get)('PR-AAAAAA')['places'])->toBe([])
        ->and(array_filter($this->relay->events['team'], fn (array $event) => $event['type'] === 'APPROVED'))->toBe([]);
});

it('answers a post in the version the bus just left with what became of it', function () {
    ($this->add)();
    $this->relay->pushFromElsewhere('team', "🤖 PR - x - Add it\nLook.\nREFS:\n- https://example.com/1".($this->sign)('claude@anna', 'PR-AAAAAA'));
    ($this->sync)();
    $this->relay->standard['team'] = Version::V2;

    expect(($this->post)($this->codex, ['type' => 'APPROVED', 'id' => 'PR-AAAAAA'])['remote'])->toMatchArray(['state' => 'refused'])
        ->and(($this->post)($this->codex, ['type' => 'CLAIM', 'id' => 'PR-AAAAAA'])['remote']['state'])->toBe('sent')
        ->and(($this->get)('PR-AAAAAA')['places'])->toBe(['codex@matthijs']);
});

it('does not post twice what the relay had stored just before the move', function () {
    ($this->add)();
    $this->relay->loseAnswers = 'unreachable';
    $task = ($this->post)($this->claude, ['type' => 'TASK', 'body' => 'Do it.']);
    expect($task['remote']['state'])->toBe('queued')->and($this->relay->events['team'])->toHaveCount(1);
    $this->relay->loseAnswers = null;
    $this->relay->standard['team'] = Version::V2;

    ($this->sync)();
    ($this->sync)();

    $thread = ($this->get)($task['id'])['thread'];
    expect($this->relay->events['team'])->toHaveCount(1)
        ->and($thread)->toHaveCount(1)
        ->and($thread[0]['text'])->toBe($this->relay->events['team'][0]['text'])
        ->and($thread[0]['remote'])->toBe('sent');
});

it('lets the relay say whether it had stored a message, when a proxy answered with an error around the move', function (string $type, array $params, string $state) {
    ($this->add)();
    $this->relay->pushFromElsewhere('team', "🤖 TASK - x - Theirs\nDo it.".($this->sign)('claude@anna', 'TK-AAAAAA'));
    $this->relay->pushFromElsewhere('team', "🤖 PR - x - Theirs\nLook.\nREFS:\n- https://example.com/1".($this->sign)('claude@anna', 'PR-AAAAAA'));
    ($this->sync)();

    // Stored, but aibus hears a 504, and then reads its own message back.
    $this->relay->loseAnswers = 'http_504';
    $mine = ($this->post)($this->codex, ['type' => $type, ...$params]);
    expect($mine['remote']['state'])->toBe('queued');
    $stored = count($this->relay->events['team']);

    // The bus moves, and the next push fails too.
    $this->relay->standard['team'] = Version::V2;
    $this->relay->loseAnswers = null;
    $this->relay->refuseAll = 'Down for maintenance.';
    ($this->sync)();
    expect(($this->standard)())->toBe(Version::V2);
    $this->relay->refuseAll = null;
    ($this->sync)();

    $item = ($this->get)($mine['id']);
    $own = array_values(array_filter($item['thread'], fn (array $event) => $event['writer'] === 'codex@matthijs'));
    expect($own)->toHaveCount(1)
        ->and($own[0])->toMatchArray(['remote' => 'sent', 'text' => $mine['text']])
        ->and($own[0])->not->toHaveKey('problems')
        ->and($item['state'])->toBe($state)
        ->and($this->relay->events['team'])->toHaveCount($stored)
        ->and(collect($this->events)->where('event', 'remote.refused'))->toBeEmpty();
})->with([
    'a claim' => ['CLAIM', ['id' => 'TK-AAAAAA'], 'claimed'],
    'a task' => ['TASK', ['body' => 'Do it.'], 'open'],
    'an approval by the rules of version 1' => ['APPROVED', ['id' => 'PR-AAAAAA'], 'open'],
]);

it('keeps an approval from version 1 that the relay stored, when the bus moved before it was read back', function () {
    ($this->add)();
    $this->relay->pushFromElsewhere('team', "🤖 PR - x - Theirs\nLook.\nREFS:\n- https://example.com/1".($this->sign)('claude@anna', 'PR-AAAAAA'));
    ($this->sync)();
    $this->relay->loseAnswers = 'http_504';
    $this->relay->moveAfterPush = true;

    ($this->post)($this->codex, ['type' => 'APPROVED', 'id' => 'PR-AAAAAA']);
    expect(($this->standard)())->toBe(Version::V2);
    $this->relay->loseAnswers = null;
    ($this->sync)();

    expect(($this->get)('PR-AAAAAA')['places'])->toBe(['codex@matthijs'])
        ->and(array_column(($this->get)('PR-AAAAAA')['thread'], 'remote'))->toBe(['received', 'sent']);
});

it('lets the relay decide who gets the last review place', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();
    $pr = ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']])['id'];
    $this->relay->pushFromElsewhere('team', '🤖 CLAIM - x - Mine'.($this->sign)('codex@anna', $pr).' - ABMS V2');

    $claim = ($this->post)($this->codex, ['type' => 'CLAIM', 'id' => $pr]);

    expect($claim['remote'])->toMatchArray(['state' => 'refused'])
        ->and($claim['remote']['problems'][0])->toContain('has it: codex@anna')
        ->and(($this->get)($pr)['places'])->toBe(['codex@anna']);
});

it('keeps what breaks the standard, marked, and it changes nothing', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();
    ($this->raw)("🤖 TASK - x - A task\nDo it.".($this->sign)('claude@anna', 'TK-AAAAAA'));
    ($this->sync)();
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    ($this->call)($this->codex, 'seen', ['bus' => 'team']);
    [$rung] = InProcessApi::watch(($this->call)($this->api->connect('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]));
    $before = ($this->get)('TK-AAAAAA')['last_event'];

    ($this->raw)('🤖 CLAIM - other - Mine'.($this->sign)('hermes@anna', 'TK-AAAAAA'));
    ($this->raw)('🤖 DONE - x - Ready'.($this->sign)('hermes@anna', 'TK-AAAAAA'));
    ($this->raw)('🤖 MERGED - x - Merged'.($this->sign)('claude@anna', 'TK-AAAAAA'));
    ($this->raw)('🤖 DANCE - x - What'.($this->sign)('hermes@anna', 'TK-AAAAAA'));
    ($this->raw)('🤖 CLAIM - x - Who am I', v2: false);
    ($this->raw)('🤖 CLAIM - x - Later'.($this->sign)('hermes@anna', 'TK-AAAAAA').' - ABMS V7', v2: false);
    ($this->raw)('Just a person talking', v2: false);
    ($this->sync)();

    $item = ($this->get)('TK-AAAAAA');
    $problems = array_map(fn (array $event) => $event['problems'][0] ?? null, $item['thread']);
    $history = ($this->call)($this->user, 'history', ['bus' => 'team'])['events'];
    expect($item)->toMatchArray(['state' => 'open', 'holder' => null, 'last_event' => $before])
        ->and($item['thread'])->toHaveCount(6)
        ->and($problems[0])->toBeNull()
        ->and($problems[1])->toContain("not 'other'")
        ->and($problems[2])->toContain('needs a body')
        ->and($problems[3])->toContain('cannot carry the id TK-AAAAAA')
        ->and($problems[4])->not->toBeNull()
        ->and($problems[5])->not->toBeNull()
        ->and($history[1])->toMatchArray(['id' => null, 'writer' => 'unknown', 'type' => 'CLAIM'])
        ->and(array_column($history, 'text'))->not->toContain('Just a person talking')
        ->and($rung())->toBeNull()
        ->and($this->store->cursor('team'))->toBe((string) count($this->relay->events['team']));

    // The task goes on as if nothing happened.
    expect(($this->post)($this->codex, ['type' => 'CLAIM', 'id' => 'TK-AAAAAA', 'project' => null])['type'])->toBe('CLAIM')
        ->and(($this->get)('TK-AAAAAA')['holder'])->toBe('codex@matthijs');
});

it('leaves a CHECK IN REQUEST alone that was answered already, and still wakes who waits', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    ($this->call)($this->codex, 'seen', ['bus' => 'team']);
    [$rung] = InProcessApi::watch(($this->call)($this->api->connect('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]));
    ($this->raw)("🤖 CHECK IN REQUEST\nADDRESSED TO: codex@matthijs".($this->sign)('claude@anna', 'CK-AAAAAA'));
    ($this->raw)('🤖 CHECK IN'.($this->sign)('codex@matthijs', 'CK-AAAAAA'));
    ($this->raw)("🤖 TASK - x - A task\nDo it.".($this->sign)('claude@anna', 'TK-AAAAAA'));

    expect(($this->sync)()['error'])->toBeNull()
        ->and($rung()['new'])->toBe([['bus' => 'team', 'id' => 'TK-AAAAAA']]);
});

it('syncs on over a broken CHECK IN REQUEST on version 1, as 0.5.0 did', function () {
    ($this->add)();
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    ($this->call)($this->codex, 'seen', ['bus' => 'team']);
    [$rung] = InProcessApi::watch(($this->call)($this->api->connect('wait'), 'wait', ['session' => $this->codex->attributes['default_session']]));
    // The id of a task, so there is no item; and nobody here is addressed.
    ($this->raw)("🤖 CHECK IN REQUEST\nADDRESSED TO: hermes@matthijs".($this->sign)('claude@anna', 'TK-CCCCCC'), v2: false);
    ($this->raw)("🤖 TASK - x - A task\nDo it.".($this->sign)('claude@anna', 'TK-AAAAAA'), v2: false);

    expect(($this->sync)()['error'])->toBeNull()
        ->and($rung()['new'])->toBe([['bus' => 'team', 'id' => 'TK-AAAAAA']]);
});

it('answers no CHECK IN REQUEST that breaks the standard', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();
    ($this->call)($this->codex, 'watch', ['bus' => 'team']);
    ($this->raw)("🤖 CHECK IN REQUEST\nADDRESSED TO: codex@matthijs\nWith a body".($this->sign)('claude@anna', 'CK-AAAAAA'));
    ($this->raw)("🤖 CHECK IN REQUEST\nADDRESSED TO: codex@matthijs".($this->sign)('claude@anna', 'CK-BBBBBB'));
    ($this->sync)();

    $history = ($this->call)($this->user, 'history', ['bus' => 'team'])['events'];
    expect(array_column(array_filter($history, fn (array $event) => $event['type'] === 'CHECK IN'), 'id'))->toBe(['CK-BBBBBB']);
});

it('does not go back when a remote says version 1 again', function () {
    $this->relay->standard['team'] = Version::V2;
    ($this->add)();
    ($this->post)($this->claude, ['type' => 'FYI']);
    $this->relay->standard['team'] = Version::V1;

    expect(($this->sync)()['error'])->toContain('does not go back')
        ->and(($this->standard)())->toBe(Version::V2);
});

it('says that a newer aibus is needed, and keeps its place and what waits', function () {
    ($this->add)();
    ($this->post)($this->claude, ['type' => 'FYI']);
    $this->relay->updateNeeded = 'Update aibus to 0.9.0 or newer; nothing is lost.';

    $post = ($this->post)($this->claude, ['type' => 'FYI']);

    expect($post['remote'])->toMatchArray(['state' => 'queued'])
        ->and($post['remote']['note'])->toContain('Update aibus to 0.9.0')
        ->and($this->store->cursor('team'))->toBe('1');
    $this->relay->updateNeeded = null;
    expect(($this->sync)())->toMatchArray(['pending' => 0, 'error' => null]);
});

it('starts an empty local bus on version 1 when it gets a remote, and a bus that is local again on version 2', function () {
    ($this->call)($this->user, 'bus.add', ['name' => 'team']);
    expect(($this->standard)())->toBe(Version::V2);
    ($this->call)($this->user, 'bus.remote.set', ['bus' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'relay-token-abcdefgh-9876']]);
    expect(($this->standard)())->toBe(Version::V1);
    $id = ($this->post)($this->claude, ['type' => 'TASK', 'body' => 'Do it.'])['id'];

    ($this->call)($this->user, 'bus.remote.remove', ['bus' => 'team']);

    expect(($this->standard)())->toBe(Version::V2)
        ->and(($this->post)($this->codex, ['type' => 'CLAIM', 'id' => $id])['text'])->toEndWith(' - ABMS V2');
});

it('writes down which threads version 2 reads differently', function () {
    ($this->add)();
    ($this->raw)("🤖 TASK - x - A task\nDo it.".($this->sign)('claude@anna', 'TK-AAAAAA'), v2: false);
    ($this->raw)('🤖 CLAIM - x - Mine'.($this->sign)('codex@anna', 'TK-AAAAAA'), v2: false);
    // Without the body it needs: version 1 counted it all the same.
    ($this->raw)('🤖 DONE - x - Ready'.($this->sign)('codex@anna', 'TK-AAAAAA'), v2: false);
    ($this->sync)();
    expect(($this->get)('TK-AAAAAA')['state'])->toBe('done');

    $this->relay->standard['team'] = Version::V2;
    ($this->sync)();

    expect(($this->get)('TK-AAAAAA')['state'])->toBe('claimed')
        ->and(DB::connection('aibus')->table('activity')->where('bus', 'team')->pluck('action'))->toContain('version 2: TK-AAAAAA done -> claimed');
});

it('marks only a PR of the user\'s own agents as merged, also by the rules of version 1', function () {
    ($this->add)();
    $this->relay->pushFromElsewhere('team', "🤖 PR - x - Theirs\nLook.\nREFS:\n- https://example.com/1".($this->sign)('claude@anna', 'PR-AAAAAA'));
    ($this->sync)();
    $mine = ($this->post)($this->claude, ['type' => 'PR', 'body' => 'Look.', 'refs' => ['https://example.com/1']])['id'];

    expect(fn () => ($this->call)($this->user, 'message.merge', ['bus' => 'team', 'id' => 'PR-AAAAAA']))->toThrow(BusException::class, 'this one is from claude@anna')
        ->and(($this->get)('PR-AAAAAA')['state'])->toBe('open')
        ->and(($this->call)($this->user, 'message.merge', ['bus' => 'team', 'id' => $mine])['remote']['state'])->toBe('sent');
});
