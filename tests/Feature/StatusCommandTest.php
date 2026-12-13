<?php

beforeEach(function () {
    useTemporaryHome();
});

it('says when the server is not running, and shows it when it is', function () {
    $this->artisan('status')->expectsOutputToContain('aibus serve is not running')->assertExitCode(1);

    startServer();

    $this->artisan('status')->expectsOutputToContain('local')->assertExitCode(0);
    $this->artisan('status --json')->expectsOutputToContain('"running":true')->assertExitCode(0);
});
