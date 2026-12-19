<?php

use App\Aibus\Bus\BusException;

beforeEach(function () {
    useTemporaryHome();
    startServer();
    $this->closedTask = function () {
        $task = serverClient()->call('message.post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.']);
        serverClient()->call('message.close', ['id' => $task['id']]);

        return $task['id'];
    };
});

it('removes closed items older than the given days, after a yes', function () {
    $closed = ($this->closedTask)();
    serverClient()->call('message.post', ['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Still open?', 'body' => 'Yes.']);

    $this->artisan('item:prune --days=0')
        ->expectsConfirmation('Remove 1 closed item finished more than 0 days ago, with its messages? This cannot be undone.', 'yes')
        ->expectsOutputToContain('Removed 1 closed item.')
        ->assertExitCode(0);

    expect(fn () => serverClient()->call('message.get', ['id' => $closed]))->toThrow(BusException::class)
        ->and(serverClient()->call('message.list')['items'])->toHaveCount(1);
});

it('keeps everything on a no', function () {
    $closed = ($this->closedTask)();

    $this->artisan('item:prune --days=0')
        ->expectsConfirmation('Remove 1 closed item finished more than 0 days ago, with its messages? This cannot be undone.', 'no')
        ->assertExitCode(0);

    expect(serverClient()->call('message.get', ['id' => $closed])['state'])->toBe('cancelled');
});

it('skips the question with --force, and keeps closed items younger than the days', function () {
    ($this->closedTask)();

    $this->artisan('item:prune --force')->expectsOutputToContain('Nothing to remove: no closed item is older than 30 days.')->assertExitCode(0);
});

it('shows the daily cleanup in serve:status', function () {
    $this->artisan('serve:status')->expectsOutputToContain('Closed items older than 30 days are removed every day; last run')->assertExitCode(0);
});
