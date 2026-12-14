<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('closes an item as the user', function () {
    $task = serverClient()->call('message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.']);

    $this->artisan("item:close {$task['id']} --reason=\"Not needed anymore\"")->expectsOutputToContain('Closed local/')->assertExitCode(0);

    expect(serverClient()->call('message.get', ['id' => $task['id']])['state'])->toBe('cancelled');
});
