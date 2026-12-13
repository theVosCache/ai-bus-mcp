<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('adds a bus and refuses a bad name', function () {
    $this->artisan('bus:add second')->expectsOutputToContain('Added bus second.')->assertExitCode(0);
    $this->artisan('bus:add "Bad Name"')->expectsOutputToContain('not a bus name')->assertExitCode(1);

    expect(array_column(serverClient()->call('bus.list')['buses'], 'name'))->toBe(['local', 'second']);
});
