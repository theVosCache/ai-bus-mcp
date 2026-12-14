<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('posts a task as the user', function () {
    $this->artisan('item:post "Add a health check" --project=webshop-api --to=codex@matthijs --body="Add GET /health."')
        ->expectsOutputToContain('Posted local/TK-')->assertExitCode(0);

    $item = serverClient()->call('message.list')['items'][0];
    expect($item)->toMatchArray(['type' => 'TASK', 'poster' => 'user@matthijs', 'addressed_to' => 'codex@matthijs']);
});

it('shows why a post is refused', function () {
    $this->artisan('item:post "Add a health check" --project=webshop-api --body=""')->expectsOutputToContain('needs a body')->assertExitCode(1);
});
