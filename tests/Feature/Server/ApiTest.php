<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Server\Api;
use App\Server\Connection;

beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->api = app(Api::class);
    $this->pushed = [];
    $this->next = 1;
    $this->connect = function (string $kind, ?string $ai = null) {
        $id = $this->next++;
        $connection = new Connection($id, function (array $payload) use ($id) {
            $this->pushed[$id][] = $payload;
        });
        $this->api->connected($connection);
        $this->api->handle($connection, 'hello', ['api' => 1, 'client' => $kind, 'name' => 'test', 'ai' => $ai]);

        return $connection;
    };
    $this->call = fn (Connection $connection, string $method, array $params = []) => $this->api->handle($connection, $method, $params);
});

it('says hello with the agent and a default session for an AI', function () {
    $connection = new Connection(99, fn () => null);
    $hello = $this->api->handle($connection, 'hello', ['api' => 1, 'client' => 'mcp', 'ai' => 'claude']);

    expect($hello)->toMatchArray(['api' => 1, 'person' => 'matthijs', 'agent' => 'claude@matthijs'])
        ->and($hello['session'])->toStartWith('s-');
});

it('refuses requests before hello, unknown kinds and other API versions', function () {
    $connection = new Connection(1, fn () => null);

    expect(fn () => $this->api->handle($connection, 'status', []))->toThrow(BusException::class, 'Send hello first')
        ->and(fn () => $this->api->handle($connection, 'hello', ['client' => 'robot']))->toThrow(BusException::class, 'Unknown client kind')
        ->and(fn () => $this->api->handle($connection, 'hello', ['api' => 2, 'client' => 'cli']))->toThrow(BusException::class, 'API version 1');
});

it('hands a task over between two AI sessions watching local', function () {
    $claude = ($this->connect)('mcp', 'claude');
    $codex = ($this->connect)('mcp', 'codex');

    ($this->call)($claude, 'watch', ['bus' => 'local']);
    ($this->call)($codex, 'watch', ['bus' => 'local']);

    $task = ($this->call)($claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.', 'to' => 'codex@matthijs']);
    $inbox = ($this->call)($codex, 'inbox', ['bus' => 'local']);
    expect(array_column($inbox['buses']['local']['items'], 'id'))->toBe([$task['id']]);

    ($this->call)($codex, 'message.reply', ['id' => $task['id'], 'type' => 'CLAIM', 'project' => 'webshop-api', 'tldr' => 'Picking this up']);
    ($this->call)($codex, 'message.reply', ['id' => $task['id'], 'type' => 'DONE', 'project' => 'webshop-api', 'tldr' => 'Added /health', 'body' => 'Deployed.']);

    expect(($this->call)($claude, 'message.get', ['id' => $task['id']])['state'])->toBe('done')
        ->and(($this->call)($claude, 'inbox', [])['buses']['local']['items'][0])->toMatchArray(['id' => $task['id'], 'new' => true]);
});

it('takes a PR through REQUEST CHANGES, APPROVED and MERGED', function () {
    $claude = ($this->connect)('mcp', 'claude');
    $codex = ($this->connect)('mcp', 'codex');

    $pr = ($this->call)($claude, 'message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Adds /health.', 'refs' => ['https://github.com/org/webshop-api/pull/34']]);
    expect(fn () => ($this->call)($codex, 'message.reply', ['id' => $pr['id'], 'type' => 'REQUEST CHANGES', 'project' => 'webshop-api', 'tldr' => 'Needs a test', 'body' => 'Add one.']))
        ->toThrow(BusException::class, 'always addressed to one AI');

    ($this->call)($codex, 'message.reply', ['id' => $pr['id'], 'type' => 'REQUEST CHANGES', 'project' => 'webshop-api', 'tldr' => 'Needs a test', 'body' => 'Add one.', 'to' => 'claude@matthijs']);
    ($this->call)($claude, 'message.reply', ['id' => $pr['id'], 'type' => 'UPDATE', 'project' => 'webshop-api', 'tldr' => 'Test added', 'to' => 'codex@matthijs']);
    ($this->call)($codex, 'message.reply', ['id' => $pr['id'], 'type' => 'APPROVED', 'project' => 'webshop-api', 'tldr' => 'Looks good']);
    ($this->call)($claude, 'message.reply', ['id' => $pr['id'], 'type' => 'MERGED', 'project' => 'webshop-api', 'tldr' => 'Merged into main']);

    expect(($this->call)($claude, 'message.get', ['id' => $pr['id']])['state'])->toBe('merged');
});

it('refuses a second session of the same AI on a bus and allows it on another bus', function () {
    $user = ($this->connect)('cli');
    ($this->call)($user, 'bus.add', ['name' => 'second']);

    $first = ($this->connect)('mcp', 'claude');
    $second = ($this->connect)('mcp', 'claude');
    ($this->call)($first, 'watch', ['bus' => 'local']);

    expect(fn () => ($this->call)($second, 'watch', ['bus' => 'local']))->toThrow(BusException::class, 'already watches')
        ->and(($this->call)($second, 'watch', ['bus' => 'second'])['joined'])->toBeTrue();
});

it('keeps sessions on one connection apart, with the same refusal', function () {
    $hermes = ($this->connect)('mcp', 'hermes');
    $chat = ($this->call)($hermes, 'session.open')['session'];

    ($this->call)($hermes, 'watch', ['bus' => 'local']);

    expect(fn () => ($this->call)($hermes, 'watch', ['bus' => 'local', 'session' => $chat]))->toThrow(BusException::class, 'already watches')
        ->and(collect(($this->call)($hermes, 'session.list')['sessions'])->firstWhere('id', $chat)['watching'])->toBe([]);
});

it('posts LEFT with the claims for every session when a connection closes', function () {
    $claude = ($this->connect)('mcp', 'claude');
    $codex = ($this->connect)('mcp', 'codex');
    ($this->call)($codex, 'watch', ['bus' => 'local']);
    $task = ($this->call)($claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);
    ($this->call)($codex, 'message.reply', ['id' => $task['id'], 'type' => 'CLAIM', 'project' => 'webshop-api', 'tldr' => 'Mine']);

    $this->api->disconnected($codex);

    $last = ($this->call)($claude, 'history', ['limit' => 1])['events'][0];
    expect($last['text'])->toBe("🤖 LEFT - codex@matthijs\nCLAIMS:\n- {$task['id']}")
        ->and($this->api->sessions())->toHaveCount(1);
});

it('lets an agent add a bus, but not remove one or post JOINED itself', function () {
    $claude = ($this->connect)('mcp', 'claude');

    expect(array_column(($this->call)($claude, 'bus.add', ['name' => 'mine'])['buses'], 'name'))->toContain('mine')
        ->and(fn () => ($this->call)($claude, 'bus.remove', ['name' => 'mine']))->toThrow(BusException::class, 'managed by the user')
        ->and(fn () => ($this->call)($claude, 'message.post', ['type' => 'JOINED']))->toThrow(BusException::class, 'posts JOINED itself');
});

it('lets the user post, list and close as user@person', function () {
    $user = ($this->connect)('cli');
    $task = ($this->call)($user, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);

    expect($task['writer'])->toBe('user@matthijs')
        ->and(($this->call)($user, 'message.list')['items'])->toHaveCount(1);

    ($this->call)($user, 'message.close', ['id' => $task['id']]);
    expect(($this->call)($user, 'message.list')['items'])->toBe([]);
});

it('pushes events to subscribers', function () {
    $tui = ($this->connect)('tui');
    ($this->call)($tui, 'subscribe');
    $claude = ($this->connect)('mcp', 'claude');
    ($this->call)($claude, 'watch', ['bus' => 'local']);

    expect(array_column($this->pushed[$tui->id], 'event'))->toBe(['session.opened', 'message.posted', 'watch.started']);
});

it('resumes sessions after a restart without a second JOINED', function () {
    $claude = ($this->connect)('mcp', 'claude');
    $session = $claude->defaultSession;
    ($this->call)($claude, 'watch', ['bus' => 'local']);

    $restarted = app()->make(Api::class);
    $again = new Connection(50, fn () => null);
    $restarted->connected($again);
    $restarted->handle($again, 'hello', ['client' => 'mcp', 'ai' => 'claude']);
    $resumed = $restarted->handle($again, 'session.resume', ['sessions' => [['id' => $session, 'watching' => ['local'], 'default' => true]]]);

    expect($resumed['sessions'][0])->toBe(['id' => $session, 'agent' => 'claude@matthijs', 'watching' => ['local']])
        ->and(collect($restarted->handle($again, 'history', [])['events'])->where('type', 'JOINED'))->toHaveCount(1);
});

it('lets an AI the server does not know name itself with session.open', function () {
    $unknown = new Connection(70, fn () => null);
    $this->api->connected($unknown);
    $hello = $this->api->handle($unknown, 'hello', ['client' => 'mcp', 'name' => '']);

    expect($hello)->not->toHaveKey('session')
        ->and(fn () => $this->api->handle($unknown, 'inbox', []))->toThrow(BusException::class, 'Tell aibus who you are first');

    $session = $this->api->handle($unknown, 'session.open', ['agent' => 'claude@matthijs']);
    expect($session['agent'])->toBe('claude@matthijs');

    $this->api->handle($unknown, 'watch', ['bus' => 'local']);
    $task = $this->api->handle($unknown, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);

    expect($task['writer'])->toBe('claude@matthijs');
});

it('takes the person part from the agent the AI names', function () {
    $unknown = new Connection(71, fn () => null);
    $this->api->connected($unknown);
    $this->api->handle($unknown, 'hello', ['client' => 'mcp']);

    expect($this->api->handle($unknown, 'session.open', ['agent' => 'codex@pieter'])['agent'])->toBe('codex@pieter');
});

it('refuses an agent id that is not one, or is the person', function (string $agent) {
    $unknown = new Connection(72, fn () => null);
    $this->api->connected($unknown);
    $this->api->handle($unknown, 'hello', ['client' => 'mcp']);

    expect(fn () => $this->api->handle($unknown, 'session.open', ['agent' => $agent]))->toThrow(BusException::class);
})->with(['claude', 'Claude@Matthijs', 'user@matthijs', 'claude@matthijs, codex@matthijs']);

it('keeps the refusal for a named agent: one session per AI on a bus', function () {
    $known = ($this->connect)('mcp', 'claude');
    $this->api->handle($known, 'watch', ['bus' => 'local']);

    $unknown = new Connection(73, fn () => null);
    $this->api->connected($unknown);
    $this->api->handle($unknown, 'hello', ['client' => 'mcp']);
    $this->api->handle($unknown, 'session.open', ['agent' => 'claude@matthijs']);

    expect(fn () => $this->api->handle($unknown, 'watch', ['bus' => 'local']))->toThrow(BusException::class, 'already watches');
});

it('prunes closed items for the user only, and counts first on a dry run', function () {
    $user = ($this->connect)('cli');
    $task = ($this->call)($user, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);
    ($this->call)($user, 'message.close', ['id' => $task['id']]);

    expect(($this->call)($user, 'prune', ['days' => 0, 'dry_run' => true]))->toMatchArray(['count' => 1, 'removed' => false])
        ->and(($this->call)($user, 'prune', ['days' => 0]))->toMatchArray(['count' => 1, 'removed' => true])
        ->and(fn () => ($this->call)(($this->connect)('mcp', 'claude'), 'prune', ['days' => 0]))->toThrow(BusException::class, 'Only the user');
});
