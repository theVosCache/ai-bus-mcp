<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusStore;
use App\Aibus\Standard\V1\AgentId;
use App\Server\Api;
use App\Server\Connection;
use App\Server\Deferred;
use App\Server\ManualTimers;

beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->timers = new ManualTimers;
    $this->api = app(Api::class);
    $this->api->useTimers($this->timers);
    $this->next = 1;
    $this->connect = function (string $kind, ?string $ai = null) {
        $connection = new Connection($this->next++, fn () => null);
        $this->api->connected($connection);
        $this->api->handle($connection, 'hello', ['client' => $kind, 'ai' => $ai]);

        return $connection;
    };
    $this->call = fn (Connection $connection, string $method, array $params = []) => $this->api->handle($connection, $method, $params);
    $this->waitFor = function (string $session, int $timeout = 3600) {
        $result = null;
        $answer = ($this->call)(($this->connect)('wait'), 'wait', ['session' => $session, 'timeout' => $timeout]);
        if ($answer instanceof Deferred) {
            $answer->bind(function (array $value) use (&$result) {
                $result = $value;
            });

            return [$answer, function () use (&$result) {
                return $result;
            }];
        }

        return [null, fn () => $answer];
    };

    $this->claude = ($this->connect)('mcp', 'claude');
    $this->codex = ($this->connect)('mcp', 'codex');
    ($this->call)($this->codex, 'watch', ['bus' => 'local']);
});

it('waits until something arrives for the session, with ids only', function () {
    [$deferred, $result] = ($this->waitFor)($this->codex->defaultSession);
    expect($deferred)->toBeInstanceOf(Deferred::class)->and($result())->toBeNull();

    $task = ($this->call)($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.', 'to' => 'codex@matthijs']);

    expect($result())->toBe(['agent' => 'codex@matthijs', 'new' => [['bus' => 'local', 'id' => $task['id']]]]);
});

it('answers at once when something new is already there', function () {
    $task = ($this->call)($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);

    [$deferred, $result] = ($this->waitFor)($this->codex->defaultSession);

    expect($deferred)->toBeNull()
        ->and($result()['new'])->toBe([['bus' => 'local', 'id' => $task['id']]]);

    [$again] = ($this->waitFor)($this->codex->defaultSession);
    expect($again)->toBeInstanceOf(Deferred::class);
});

it('says nothing new at the timeout', function () {
    [, $result] = ($this->waitFor)($this->codex->defaultSession, 60);
    $this->timers->fire();

    expect($result())->toBe(['agent' => 'codex@matthijs', 'new' => []]);
});

it('is not woken by its own posts or by JOINED and LEFT', function () {
    [, $result] = ($this->waitFor)($this->codex->defaultSession);

    ($this->call)($this->codex, 'message.post', ['type' => 'FYI', 'tldr' => 'Staging is down until 14:00']);
    ($this->call)($this->claude, 'watch', ['bus' => 'local']);

    expect($result())->toBeNull();
});

it('refuses an unknown session and a session that watches nothing', function () {
    $wait = ($this->connect)('wait');

    expect(fn () => ($this->call)($wait, 'wait', ['session' => 's-nothere']))->toThrow(BusException::class, "no session 's-nothere'")
        ->and(fn () => ($this->call)($wait, 'wait', ['session' => $this->claude->defaultSession]))->toThrow(BusException::class, 'watches no bus');
});

it('ends the wait when the session ends', function () {
    [, $result] = ($this->waitFor)($this->codex->defaultSession);

    $this->api->disconnected($this->codex);

    expect($result())->toMatchArray(['new' => [], 'ended' => true]);
});

it('answers a CHECK IN REQUEST for a watching agent without waking it', function () {
    [, $result] = ($this->waitFor)($this->codex->defaultSession);

    $request = ($this->call)($this->claude, 'message.post', ['type' => 'CHECK IN REQUEST', 'to' => 'codex@matthijs']);

    $item = ($this->call)($this->claude, 'message.get', ['id' => $request['id']]);
    expect($item['state'])->toBe('answered')
        ->and(end($item['thread'])['text'])->toBe("🤖 CHECK IN\n\nSIGNED BY: Matthijs's Codex (codex@matthijs) - {$request['id']}")
        ->and($result())->toBeNull();
});

it('ends watching after 2 hours without a sign of life, without posting', function () {
    $this->travel(119)->minutes();
    $this->timers->tick();
    expect(app(BusStore::class)->isWatching('local', AgentId::parse('codex@matthijs')))->toBeTrue();

    $this->travel(2)->minutes();
    $this->timers->tick();

    expect(app(BusStore::class)->isWatching('local', AgentId::parse('codex@matthijs')))->toBeFalse()
        ->and(collect(($this->call)($this->claude, 'history')['events'])->pluck('type')->all())->toBe(['JOINED'])
        ->and(($this->call)($this->claude, 'session.list')['sessions'][1]['watching'])->toBe([]);
});

it('counts a wait as a sign of life', function () {
    $this->travel(100)->minutes();
    ($this->waitFor)($this->codex->defaultSession);
    $this->travel(100)->minutes();
    $this->timers->tick();

    expect(app(BusStore::class)->isWatching('local', AgentId::parse('codex@matthijs')))->toBeTrue();
});

it('ends watching when a CHECK IN REQUEST stays unanswered for 15 minutes', function () {
    $hermes = AgentId::parse('hermes@matthijs');
    app(BusStore::class)->watch('local', $hermes);
    ($this->call)($this->claude, 'message.post', ['type' => 'CHECK IN REQUEST', 'to' => 'hermes@matthijs']);

    $this->travel(16)->minutes();
    app(BusStore::class)->signOfLife('local', $hermes);
    $this->timers->tick();

    expect(app(BusStore::class)->isWatching('local', $hermes))->toBeFalse();
});
