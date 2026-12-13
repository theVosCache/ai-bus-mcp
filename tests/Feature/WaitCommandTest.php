<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
    $this->codex = serverClient(['client' => 'mcp', 'ai' => 'codex']);
    $this->session = $this->codex->call('watch', ['bus' => 'local'])['session'];
});

it('prints the ids of what is new for the session and exits 0', function () {
    $task = serverClient()->call('message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.', 'to' => 'codex@matthijs']);

    $this->artisan("wait --session={$this->session} --timeout=5")
        ->expectsOutput("aibus: 1 new for codex@matthijs: local/{$task['id']}")
        ->assertExitCode(0);
});

it('prints nothing new at the timeout and exits 0', function () {
    $this->artisan("wait --session={$this->session} --timeout=1")
        ->expectsOutput('aibus: nothing new')
        ->assertExitCode(0);
});

it('fails for a session the server does not know', function () {
    $this->artisan('wait --session=s-nothere --timeout=1')
        ->expectsOutputToContain("no session 's-nothere'")
        ->assertExitCode(1);
});
