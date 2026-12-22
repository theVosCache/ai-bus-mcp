<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('lists the buses with the version of the message standard', function () {
    $this->artisan('bus:list')->expectsTable(['Bus', 'Default', 'Standard', 'Where', 'Watching'], [['local', 'yes', 'v2', 'local', '']])->assertExitCode(0);
});
