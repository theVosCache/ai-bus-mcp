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

it('puts the socket of the dev build in ~/.dev/aibus/, and every other one in the home', function () {
    $env = ['AIBUS_HOME' => config('aibus.home').'/data', 'HOME' => config('aibus.home')];
    $socketWith = function (string $environment) use ($env): string {
        $status = new Process([PHP_BINARY, base_path('aibus'), 'serve:status', '--json'], base_path(), [...$env, 'APP_ENV' => $environment]);
        $status->run();

        return (string) json_decode($status->getOutput(), true)['socket'];
    };

    // A worktree has a hash in the name.
    expect($socketWith('local'))->toMatch('#^'.preg_quote(config('aibus.home'), '#').'/\.dev/aibus/aibus(-[0-9a-f]{8})?\.sock$#')
        ->and($socketWith('development'))->toBe($env['AIBUS_HOME'].'/aibus.sock')
        ->and($socketWith('production'))->toBe($env['AIBUS_HOME'].'/aibus.sock');
});

it('refuses a dev build service on a home that another service has, and the other way round', function () {
    $home = config('aibus.home');
    $start = fn (string $environment) => new Process([PHP_BINARY, base_path('aibus'), 'serve:start'], base_path(), ['AIBUS_HOME' => $home, 'HOME' => $home, 'APP_ENV' => $environment], timeout: 15);

    startServer();
    $second = $start('local');
    $second->run();
    expect($second->getExitCode())->toBe(1)
        ->and($second->getOutput().$second->getErrorOutput())->toContain('already runs')
        ->and(glob($home.'/.dev/aibus/*.sock'))->toBe([])
        ->and(serverClient()->call('status')['home'])->toBe($home);

    stopServers();
    $dev = $start('local');
    $dev->start();
    $GLOBALS['aibusServers'][] = $dev;
    $dev->waitUntil(fn (string $type, string $output) => str_contains($output, 'listens on'));
    $other = $start('testing');
    $other->run();
    expect($other->getExitCode())->toBe(1);

    // Stopped, it gives the home back.
    stopServers();
    startServer();
    expect(serverClient()->call('status')['home'])->toBe($home);
});
