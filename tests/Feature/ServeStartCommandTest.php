<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Server\AibusService;
use Symfony\Component\Process\Process;

beforeEach(function () {
    useTemporaryHome();
});

it('serves the API on a socket only this user can use', function () {
    startServer();

    expect(fileperms(AibusService::socketFile()) & 0077)->toBe(0)
        ->and(substr(sprintf('%o', fileperms(config('aibus.home').'/aibus.sqlite')), -4))->toBe('0600')
        ->and(serverClient()->call('bus.list')['buses'][0]['name'])->toBe('local')
        ->and(config('aibus.home').'/standard/v1/README.md')->toBeFile();
});

it('refuses a second server for the same home folder', function () {
    startServer();

    $second = new Process([PHP_BINARY, base_path('aibus'), 'serve:start'], base_path(), ['AIBUS_HOME' => config('aibus.home')]);
    $second->run();

    expect($second->getExitCode())->toBe(1)
        ->and($second->getOutput().$second->getErrorOutput())->toContain('already runs');
});

it('starts when a stale socket file is left from a crash', function () {
    touch(AibusService::socketFile());

    startServer();

    expect(serverClient()->call('status')['buses'])->toHaveCount(1);
});

it('answers errors with a code and a message', function () {
    startServer();

    expect(fn () => serverClient()->call('message.get', ['id' => 'TK-AAAAAA']))->toThrow(BusException::class, 'no message TK-AAAAAA');
});

it('posts LEFT when an AI client is killed', function () {
    startServer();
    $claude = serverClient(['client' => 'mcp', 'ai' => 'claude']);
    $claude->call('watch', ['bus' => 'local']);

    $claude->close();
    usleep(300_000);

    $types = array_column(serverClient()->call('history')['events'], 'type');
    expect($types)->toBe(['LEFT', 'JOINED']);
});

it('connects again after a restart of the server and keeps watching', function () {
    startServer();
    $claude = serverClient(['client' => 'mcp', 'ai' => 'claude']);
    $claude->call('watch', ['bus' => 'local']);

    stopServers();
    startServer();

    $sessions = $claude->call('session.list')['sessions'];

    expect($sessions)->toHaveCount(1)
        ->and($sessions[0]['watching'])->toBe(['local'])
        ->and(array_column(serverClient()->call('history')['events'], 'type'))->toBe(['JOINED']);
});

it('resumes a session that named itself after a restart', function () {
    startServer();
    $desktop = serverClient(['client' => 'mcp', 'name' => '']);
    $desktop->call('session.open', ['agent' => 'claude@matthijs']);
    $desktop->call('watch', ['bus' => 'local']);

    stopServers();
    startServer();

    $sessions = $desktop->call('session.list')['sessions'];
    expect($sessions)->toHaveCount(1)
        ->and($sessions[0])->toMatchArray(['agent' => 'claude@matthijs', 'watching' => ['local']])
        ->and($desktop->call('inbox')['agent'])->toBe('claude@matthijs');
});
