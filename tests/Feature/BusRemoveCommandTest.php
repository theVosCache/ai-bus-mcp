<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('removes a bus but not the default one', function () {
    serverClient()->call('bus.add', ['name' => 'second']);

    $this->artisan('bus:remove local')->expectsOutputToContain('default bus')->assertExitCode(1);
    $this->artisan('bus:remove second')->expectsOutputToContain('Removed bus second.')->assertExitCode(0);
});
