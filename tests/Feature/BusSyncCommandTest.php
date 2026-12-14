<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
    $this->relay = startFakeRelay();
});

it('says there is nothing to sync without a remote bus', function () {
    $this->artisan('bus:sync')->expectsOutputToContain('No bus is on a remote')->assertExitCode(0);
});

it('syncs a relay bus over HTTP: posts go out, posts from elsewhere come in', function () {
    $this->artisan("bus:add team --remote=relay --set=url={$this->relay['url']}")
        ->expectsQuestion('Token: your token, made on the relay\'s tokens page', $this->relay['token'])
        ->expectsQuestion('Bus on the relay: the bus on the relay; the same name as this bus when left out (optional)', '')
        ->expectsQuestion('CA file: a CA file to trust, for a relay with a local certificate (Herd: ~/Library/Application Support/Herd/config/valet/CA/LaravelValetCASelfSigned.pem) (optional)', '')
        ->expectsOutputToContain('Added bus team on relay.')
        ->assertExitCode(0);

    $posted = serverClient()->call('message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);
    expect($posted['remote'])->toBe(['state' => 'sent', 'seq' => 1]);

    $this->artisan('bus:sync --bus=team')->expectsOutputToContain('0 waiting to be sent')->assertExitCode(0);
    expect(serverClient()->call('history', ['bus' => 'team'])['events'])->toHaveCount(1);
});

it('reports a relay it cannot reach and keeps the post', function () {
    serverClient()->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => $this->relay['url'], 'token' => $this->relay['token']]]);
    $this->relay['process']->stop(1);

    $posted = serverClient()->call('message.post', ['bus' => 'team', 'type' => 'FYI', 'tldr' => 'Staging is down']);
    expect($posted['remote']['state'])->toBe('queued');

    $this->artisan('bus:sync')->expectsOutputToContain('1 waiting to be sent')->assertExitCode(1);
    $this->artisan('bus:sync')->expectsOutputToContain('cannot be reached')->assertExitCode(1);
});

it('says what the relay did with a post from the CLI', function () {
    serverClient()->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => $this->relay['url'], 'token' => $this->relay['token']]]);

    $this->artisan('item:post "Staging is down" --type=FYI --bus=team')->expectsOutputToContain('Sent to the remote (#1).')->assertExitCode(0);
});
