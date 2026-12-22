<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
    $this->pr = fn (string $ai) => serverClient(['client' => 'mcp', 'name' => 'x', 'ai' => $ai])->call('message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Look.', 'refs' => ['https://example.com/1']])['id'];
});

it('marks a PR of the user\'s own agent as merged', function () {
    $id = ($this->pr)('claude');

    $this->artisan("item:merge local/{$id}")->expectsOutputToContain("Merged local/{$id}.")->assertExitCode(0);

    expect(serverClient()->call('message.get', ['id' => $id]))->toMatchArray(['state' => 'merged']);
});

it('says why it cannot', function () {
    $task = serverClient()->call('message.post', ['type' => 'TASK', 'project' => 'x', 'tldr' => 'Do it', 'body' => 'All.'])['id'];

    $this->artisan("item:merge {$task}")->expectsOutputToContain('not allowed in a TASK thread')->assertExitCode(1);
});
