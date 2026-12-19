<?php

use App\Aibus\Remote\ConnectLine;

beforeEach(function () {
    useTemporaryHome();
    startServer();
    $this->relay = startFakeRelay();
    serverClient()->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => $this->relay['url'], 'token' => $this->relay['token']]]);
});

it('shows and checks a bus\'s remote, with the token as its last four characters', function () {
    $this->artisan('bus:remote team')
        ->expectsOutputToContain("Remote: relay · {$this->relay['url']} · team")
        ->expectsOutputToContain('token: …1234')
        ->expectsOutputToContain('The remote knows these credentials as Matthijs (matthijs)')
        ->doesntExpectOutputToContain($this->relay['token'])
        ->assertExitCode(0);
});

it('asks a secret setting again without showing it, and refuses one the remote does not accept', function () {
    $this->artisan('bus:remote team --change=token')
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', 'wrong-token')
        ->expectsOutputToContain('does not accept the token')
        ->assertExitCode(1);

    $this->artisan('bus:remote team --change=token')
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', $this->relay['token'])
        ->expectsOutputToContain('Changed the remote of team.')
        ->assertExitCode(0);
});

it('fails with what does not match', function () {
    serverClient()->call('bus.add', ['name' => 'ops', 'remote' => 'relay', 'settings' => ['url' => $this->relay['url'], 'token' => $this->relay['token'], 'bus' => 'ops-room']]);

    $this->artisan('bus:remote ops')->expectsOutputToContain('may not use this bus on the remote')->assertExitCode(1);
    $this->artisan('bus:remote local')->expectsOutputToContain("'local' is a local bus")->assertExitCode(1);
});

it('changes what a connect line has and keeps the rest', function () {
    $line = ConnectLine::make('relay', ['url' => $this->relay['url'], 'bus' => 'team']);

    $this->artisan('bus:remote', ['name' => 'team', '--connect' => $line])
        ->expectsOutputToContain('Changed the remote of team.')
        ->expectsOutputToContain('bus: team')
        ->expectsOutputToContain('token: …1234')
        ->assertExitCode(0);

    $this->artisan('bus:remote', ['name' => 'local', '--connect' => $line])->expectsOutputToContain("'local' is not a bus on a remote.")->assertExitCode(1);
});

it('shows a bus an agent set up that waits for its token, and gives it the token', function () {
    callThroughMcp([['bus_session', ['agent' => 'claude@matthijs']], ['bus_add', ['name' => 'ops', 'remote' => 'relay', 'settings' => ['url' => $this->relay['url'], 'bus' => 'team']]]], client: 'some-client');

    $this->artisan('bus:remote ops')
        ->expectsOutputToContain('waits for its credentials')
        ->expectsOutputToContain('aibus bus:remote ops --change=token')
        ->doesntExpectOutputToContain('The remote knows these credentials')
        ->assertExitCode(1);

    $this->artisan('bus:remote ops --change=token')
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', $this->relay['token'])
        ->expectsOutputToContain('Changed the remote of ops.')
        ->expectsOutputToContain('The remote knows these credentials as Matthijs (matthijs)')
        ->assertExitCode(0);
});
