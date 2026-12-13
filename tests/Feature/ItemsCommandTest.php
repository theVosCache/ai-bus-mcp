<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('lists the open items', function () {
    $this->artisan('items')->expectsOutputToContain('Nothing open.')->assertExitCode(0);

    serverClient()->call('message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Which PHP version?', 'body' => 'Production?']);

    $this->artisan('items')->expectsOutputToContain('Which PHP version?')->assertExitCode(0);
});
