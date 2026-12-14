<?php

beforeEach(function () {
    useTemporaryHome();
});

it('says when the server is not running, and shows it when it is', function () {
    $this->artisan('serve:status')->expectsOutputToContain('The aibus server is not running')->assertExitCode(1);

    startServer();

    $this->artisan('serve:status')->expectsOutputToContain('local')->assertExitCode(0);
    $this->artisan('serve:status --json')->expectsOutputToContain('"running":true')->assertExitCode(0);
});
