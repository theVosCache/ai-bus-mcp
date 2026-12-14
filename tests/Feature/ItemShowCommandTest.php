<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('shows an item with its thread', function () {
    $task = serverClient()->call('message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.']);

    $this->artisan("item:show local/{$task['id']}")->expectsOutputToContain('Add GET /health.')->assertExitCode(0);
    $this->artisan('item:show TK-AAAAAA')->expectsOutputToContain('no message')->assertExitCode(1);
});
