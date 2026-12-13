<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('lists the buses', function () {
    $this->artisan('bus:list')->expectsOutputToContain('local')->assertExitCode(0);
});
