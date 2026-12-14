<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('lists the remote drivers and their settings', function () {
    $this->artisan('bus:drivers')
        ->expectsOutputToContain('relay')
        ->expectsOutputToContain('--set=url=…  required')
        ->expectsOutputToContain('--set=token=…  required, secret')
        ->expectsOutputToContain('--set=bus=…  optional')
        ->assertExitCode(0);
});
