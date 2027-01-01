<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Server\AibusService;
use Symfony\Component\Process\Process;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;

/**
 * API version 2 through a real socket: every method in docs/api/v2.md, the hello, and the service's lifetime.
 */

/**
 * Sends raw lines on a new connection and returns the answers, one per line sent.
 *
 * @param  list<array<string, mixed>>  $requests
 * @return list<array<string, mixed>>
 */
function rawSocket(array $requests): array
{
    $stream = stream_socket_client('unix://'.AibusService::socketFile(), $errno, $error, 2);
    $answers = [];
    foreach ($requests as $request) {
        fwrite($stream, json_encode($request)."\n");
        stream_set_timeout($stream, 5);
        $answers[] = json_decode((string) fgets($stream), true);
    }
    fclose($stream);

    return $answers;
}

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('says hello with API version 2 and refuses a version 1 hello, naming version 2', function () {
    [$v2] = rawSocket([['id' => 1, 'method' => 'hello', 'params' => ['api' => 2, 'client' => 'cli', 'name' => 'test']]]);
    [$v1] = rawSocket([['id' => 1, 'method' => 'hello', 'params' => ['api' => 1, 'client' => 'mcp', 'ai' => 'claude']]]);

    expect($v2['result'])->toHaveKeys(['api', 'version', 'service'])
        ->and($v2['result']['api'])->toBe(2)
        ->and($v1['error']['code'])->toBe('invalid')
        ->and($v1['error']['message'])->toBe('The aibus service speaks API version 2, not 1.');
});

it('documents every method the service has, and no other', function () {
    preg_match_all('/^\| `([a-z.]+)`(?:, `([a-z.]+)`)? \|/m', (string) file_get_contents(base_path('docs/api/v2.md')), $rows);
    $documented = array_values(array_filter([...$rows[1], ...$rows[2]]));
    $served = [...Service::BASE, ...array_merge(...array_map(fn (Handler $handler) => $handler->methods(), app(AibusService::class)->handlers()))];

    expect(array_values(array_unique($documented)))->toEqualCanonicalizing(array_values(array_unique($served)));
});

it('answers every method through the socket', function () {
    $relay = startFakeRelay();
    $user = serverClient();
    $claude = serverClient(['client' => 'mcp', 'name' => 'claude-code', 'ai' => 'claude']);
    $codex = serverClient(['client' => 'mcp', 'name' => 'codex-mcp-client', 'ai' => 'codex']);

    expect($claude->hello())->toMatchArray(['api' => 2, 'agent' => 'claude@matthijs'])
        ->and($user->call('status'))->toHaveKeys(['version', 'pid', 'started_at', 'clients', 'home', 'schema', 'buses', 'sessions', 'watchers', 'prune', 'remotes'])
        ->and($user->call('subscribe', ['buses' => ['local']]))->toBe(['subscribed' => ['local']])
        ->and($user->call('unsubscribe'))->toBe(['events' => []])
        ->and(array_column($user->call('bus.add', ['name' => 'side'])['buses'], 'name'))->toBe(['local', 'side'])
        ->and(collect($user->call('bus.default', ['name' => 'side'])['buses'])->firstWhere('default', true)['name'])->toBe('side')
        ->and(collect($user->call('bus.default', ['name' => 'local'])['buses'])->firstWhere('default', true)['name'])->toBe('local')
        ->and(array_column($user->call('bus.remove', ['name' => 'side'])['buses'], 'name'))->toBe(['local'])
        ->and(array_column($user->call('bus.list')['buses'], 'name'))->toBe(['local']);

    $chat = $claude->call('session.open', ['agent' => 'claude@matthijs']);
    expect($chat)->toHaveKeys(['person', 'session', 'agent'])
        ->and(array_column($claude->call('session.list')['sessions'], 'id'))->toContain($chat['session'])
        ->and($claude->call('session.resume', ['sessions' => []]))->toBe(['sessions' => []]);

    $open = fn (): array => array_column($user->call('status')['buses'], 'open', 'name');
    expect($open())->toBe(['local' => 0]);
    $fyi = $claude->call('message.post', ['type' => 'FYI', 'project' => 'webshop-api', 'tldr' => 'To count', 'body' => 'Text.'])['id'];
    expect($open())->toBe(['local' => 1])->and(array_column($user->call('bus.list')['buses'], 'open', 'name'))->toBe(['local' => 1]);
    $user->call('message.close', ['id' => $fyi, 'tldr' => 'Read it']);
    expect($open())->toBe(['local' => 0]);

    $watch = $codex->call('watch', ['bus' => 'local']);
    expect($watch)->toMatchArray(['bus' => 'local', 'joined' => true]);
    $task = $claude->call('message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.', 'to' => 'codex@matthijs']);
    $wait = serverClient(['client' => 'wait', 'name' => 'aibus wait'])->call('wait', ['session' => $watch['session'], 'timeout' => 5]);
    $inbox = $codex->call('inbox', ['bus' => 'local']);

    expect($wait['new'])->toBe([['bus' => 'local', 'id' => $task['id']]])
        ->and(array_column($inbox['buses']['local']['items'], 'id'))->toBe([$task['id']])
        ->and($codex->call('seen', ['bus' => 'local'])['bus'])->toBe('local')
        ->and($codex->call('message.reply', ['id' => $task['id'], 'type' => 'CLAIM', 'tldr' => 'Mine'])['type'])->toBe('CLAIM')
        ->and($user->call('message.list')['items'][0]['id'])->toBe($task['id'])
        ->and($user->call('message.get', ['id' => $task['id']])['state'])->toBe('claimed')
        ->and($claude->call('message.close', ['id' => $task['id']])['type'])->toBe('CLOSED')
        ->and($user->call('history', ['limit' => 1])['events'][0]['type'])->toBe('CLOSED')
        ->and($user->call('prune', ['days' => 0, 'dry_run' => true]))->toMatchArray(['removed' => false])
        ->and($codex->call('unwatch', ['bus' => 'local'])['left']['type'])->toBe('LEFT');

    expect(array_column($user->call('remote.drivers')['drivers'], 'name'))->toContain('relay');
    $user->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => $relay['url'], 'token' => $relay['token']]]);
    expect($user->call('bus.remote', ['bus' => 'team'])['handle'])->toBe('matthijs')
        ->and($user->call('bus.remote.set', ['bus' => 'team', 'settings' => ['token' => $relay['token']]])['driver'])->toBe('relay')
        ->and($user->call('bus.sync', ['bus' => 'team'])['remotes'][0]['bus'])->toBe('team')
        ->and(collect($user->call('bus.remote.remove', ['bus' => 'team'])['buses'])->firstWhere('name', 'team')['kind'])->toBe('local');

    expect(fn () => $claude->call('server.stop'))->toThrow(BusException::class, 'Only the user stops the server')
        ->and($user->call('server.stop'))->toMatchArray(['stopping' => true]);
});

it('says in status who the user is, as session.open and the messages do', function () {
    stopServers();
    startServer(['AIBUS_PERSON' => 'Anna']);
    $user = serverClient(['client' => 'gui', 'name' => 'test']);
    $claude = serverClient(['client' => 'mcp', 'name' => 'claude-code', 'ai' => 'claude']);

    $posted = $user->call('message.post', ['type' => 'FYI', 'tldr' => 'Staging is down']);

    expect($user->call('status')['person'])->toBe('anna')
        ->and($claude->call('session.open', ['agent' => 'claude@anna'])['person'])->toBe('anna')
        ->and($user->call('message.get', ['id' => $posted['id']])['poster'])->toBe('user@anna');
});

it('gives the review places, the versions and message.merge through the socket, also when a relay moves a bus', function () {
    $relay = startFakeRelay();
    $events = 'http://'.parse_url($relay['url'], PHP_URL_HOST).':'.parse_url($relay['url'], PHP_URL_PORT).'/api/v1/buses/team/events';
    $user = serverClient();
    $claude = serverClient(['client' => 'mcp', 'name' => 'claude-code', 'ai' => 'claude']);
    $codex = serverClient(['client' => 'mcp', 'name' => 'codex-mcp-client', 'ai' => 'codex']);
    $user->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => $relay['url'], 'token' => $relay['token']]]);
    $standards = fn () => array_column($user->call('bus.list')['buses'], 'standard', 'name');
    expect($standards())->toBe(['local' => 2, 'team' => 1]);

    $post = ['type' => 'PR', 'project' => 'x', 'tldr' => 'Add a health check', 'body' => 'Look.', 'refs' => ['https://example.com/1']];
    $local = $claude->call('message.post', [...$post, 'reviewers' => 2]);
    expect($local['warnings'][0])->toContain('asks for 2 reviewers')
        ->and($user->call('message.get', ['id' => $local['id']]))->toMatchArray(['reviewers' => 2, 'places' => []]);

    $pr = $claude->call('message.post', [...$post, 'bus' => 'team'])['id'];
    moveFakeRelay('team');
    // An aibus from before version 2 sends no Aibus-Standard: the relay does not give it what it cannot read.
    $context = stream_context_create(['http' => ['header' => "Authorization: Bearer {$relay['token']}", 'ignore_errors' => true]]);
    expect(json_decode((string) file_get_contents($events, false, $context), true)['code'])->toBe('update_needed');

    $user->call('bus.sync', ['bus' => 'team']);
    $claim = $codex->call('message.reply', ['bus' => 'team', 'id' => $pr, 'type' => 'CLAIM', 'tldr' => 'Mine']);
    expect($claim['remote']['state'])->toBe('sent')
        ->and($standards())->toBe(['local' => 2, 'team' => 2])
        ->and($user->call('message.get', ['bus' => 'team', 'id' => $pr]))->toMatchArray(['reviewers' => 1, 'places' => ['codex@matthijs']])
        ->and($user->call('message.merge', ['bus' => 'team', 'id' => $pr]))->toMatchArray(['type' => 'MERGED', 'writer' => 'user@matthijs'])
        ->and($user->call('message.get', ['bus' => 'team', 'id' => $pr])['state'])->toBe('merged');
});

it('stops with service.stop for the user, and refuses it for an AI', function () {
    expect(fn () => serverClient(['client' => 'mcp', 'name' => 'claude-code', 'ai' => 'claude'])->call('service.stop'))
        ->toThrow(BusException::class, 'may not call service.stop');

    expect(serverClient()->call('service.stop'))->toBe(['stopping' => true]);
    $until = microtime(true) + 5;
    while (file_exists(AibusService::socketFile()) && microtime(true) < $until) {
        usleep(50_000);
    }
    expect(AibusService::socketFile())->not->toBeFile();
});

it('stops cleanly on SIGTERM, SIGINT and SIGHUP, and starts again over what is left', function (int $signal) {
    stopServers();
    $process = startServer();
    // Running and answering (a signal while a connection is still being accepted is a race in the service package).
    serverClient()->call('status');

    $process->signal($signal);
    $process->wait();

    expect($process->getExitCode())->toBe(0)
        ->and(AibusService::socketFile())->not->toBeFile();

    touch(AibusService::socketFile());
    startServer();
    expect(serverClient()->call('status')['schema'])->toBeGreaterThan(0);
})->with(['SIGTERM' => SIGTERM, 'SIGINT' => SIGINT, 'SIGHUP' => SIGHUP]);

it('lists the grouped serve and service commands, and no serve or stop', function () {
    $list = new Process([PHP_BINARY, base_path('aibus'), 'list', '--raw'], base_path());
    $list->mustRun();
    $names = array_map(fn (string $line) => strtok($line, ' '), array_filter(explode("\n", $list->getOutput())));

    expect($names)->toContain('serve:start', 'serve:stop', 'serve:status', 'service:install', 'service:uninstall')
        ->and($names)->not->toContain('serve')
        ->and($names)->not->toContain('stop');
});

it('tries the automatic session.open again on the next call when it failed', function () {
    $client = serverClient(['client' => 'mcp', 'name' => 'odd-client', 'ai' => 'Not An AI']);

    expect(fn () => $client->call('inbox'))->toThrow(BusException::class, "'Not An AI' is not an AI name")
        // Not "tell aibus who you are": the client opens its session again instead of going on without one.
        ->and(fn () => $client->call('inbox'))->toThrow(BusException::class, "'Not An AI' is not an AI name");
});
