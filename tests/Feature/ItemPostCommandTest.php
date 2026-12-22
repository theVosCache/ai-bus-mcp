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

it('asks for a number of reviewers, and passes on the warning', function () {
    $this->artisan('item:post "Add a health check" --type=PR --project=webshop-api --body=Look. --ref=https://example.com/1 --reviewers=2')
        ->expectsOutputToContain('This PR asks for 2 reviewers')->assertExitCode(0);

    $id = serverClient()->call('message.list')['items'][0]['id'];
    $this->artisan("item:show {$id}")->expectsOutputToContain('reviewers 0/2')->assertExitCode(0);
    $this->artisan('item:list')->expectsOutputToContain('open 0/2')->assertExitCode(0);
});
