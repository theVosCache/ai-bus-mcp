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

it('gives the reason as the body, which an ASK nobody answered needs', function () {
    $ask = serverClient()->call('message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Which PHP?', 'body' => 'For production.']);

    $this->artisan("item:close {$ask['id']}")->expectsOutputToContain('needs a body with the reason')->assertExitCode(1);
    $this->artisan("item:close {$ask['id']} --reason=\"PHP 8.3.\"")->assertExitCode(0);

    $thread = serverClient()->call('message.get', ['id' => $ask['id']])['thread'];
    expect($thread[1]['text'])->toStartWith("🤖 CLOSED - webshop-api - Closed by the user\nPHP 8.3.\n");
});
