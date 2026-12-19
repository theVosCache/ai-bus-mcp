<?php

use App\Aibus\Remote\ConnectLine;

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('adds a bus and refuses a bad name', function () {
    $this->artisan('bus:add second')->expectsOutputToContain('Added bus second.')->assertExitCode(0);
    $this->artisan('bus:add "Bad Name"')->expectsOutputToContain('not a bus name')->assertExitCode(1);

    expect(array_column(serverClient()->call('bus.list')['buses'], 'name'))->toBe(['local', 'second']);
});

it('adds a bus on a remote, asking the token without showing it', function () {
    $relay = startFakeRelay();

    $this->artisan("bus:add team --remote=relay --set=url={$relay['url']}")
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', $relay['token'])
        ->expectsQuestion('Bus on the relay: the bus on the relay; the same name as this bus when left out (optional)', '')
        ->expectsQuestion('CA file: a CA file to trust, for a relay with a local certificate (Herd: ~/Library/Application Support/Herd/config/valet/CA/LaravelValetCASelfSigned.pem) (optional)', '')
        ->expectsOutputToContain('Added bus team on relay.')
        ->expectsOutputToContain('token: …1234')
        ->doesntExpectOutputToContain($relay['token'])
        ->assertExitCode(0);

    $this->artisan('bus:add other --remote=nope')->expectsOutputToContain("'nope' is not a remote driver")->assertExitCode(1);
});

it('adds a bus on a remote from a connect line in one go, without printing the token', function () {
    $relay = startFakeRelay();
    $line = ConnectLine::make('relay', ['url' => $relay['url'], 'token' => $relay['token']]);

    $this->artisan('bus:add', ['name' => 'team', '--connect' => $line])
        ->expectsOutputToContain('Added bus team on relay.')
        ->expectsOutputToContain('token: …1234')
        ->doesntExpectOutputToContain($relay['token'])
        ->assertExitCode(0);

    expect(collect(serverClient()->call('bus.list')['buses'])->firstWhere('name', 'team')['remote'])->toBe('relay');
});

it('asks what a connect line does not have, and refuses a line that is not one', function () {
    $relay = startFakeRelay();

    $this->artisan('bus:add', ['name' => 'team', '--connect' => ConnectLine::make('relay', ['url' => $relay['url'], 'bus' => 'team'])])
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', $relay['token'])
        ->expectsOutputToContain('Added bus team on relay.')
        ->assertExitCode(0);

    $this->artisan('bus:add', ['name' => 'other', '--connect' => 'aibus-remote:relay:%%%'])->expectsOutputToContain('copy the whole line again')->assertExitCode(1);
    $this->artisan('bus:add', ['name' => 'other', '--connect' => 'hello'])->expectsOutputToContain('That is not a connect line')->assertExitCode(1);
    $this->artisan('bus:add', ['name' => 'other', '--connect' => ConnectLine::make('relay', ['channel' => 'x'])])->expectsOutputToContain('a setting relay does not know: channel')->assertExitCode(1);

    expect(array_column(serverClient()->call('bus.list')['buses'], 'name'))->toBe(['local', 'team']);
});
