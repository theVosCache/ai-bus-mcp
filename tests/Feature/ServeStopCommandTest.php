<?php

use App\Aibus\Bus\BusException;
use App\Server\Server;
use App\Support\Launchd;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
});

it('stops the running server', function () {
    $process = startServer();

    $this->artisan('serve:stop')->expectsOutputToContain('The aibus server stopped.')->assertExitCode(0);

    $process->wait();
    expect($process->isRunning())->toBeFalse()
        ->and(Server::socketPath())->not->toBeFile();
});

it('says so when no server runs', function () {
    $this->artisan('serve:stop')->expectsOutputToContain('The aibus server is not running.')->assertExitCode(0);
});

it('points to service:uninstall when the launchd service keeps it running', function () {
    startServer();
    mkdir(dirname(Launchd::plistPath()), 0755, true);
    file_put_contents(Launchd::plistPath(), Launchd::plist());

    $this->artisan('serve:stop')->expectsOutputToContain('aibus service:uninstall')->assertExitCode(1);

    expect(serverClient()->call('status')['buses'])->toHaveCount(1);
});

it('does not let an AI stop the server', function () {
    startServer();

    expect(fn () => serverClient(['client' => 'mcp', 'ai' => 'claude'])->call('server.stop'))
        ->toThrow(BusException::class, 'Only the user stops the server');
});
