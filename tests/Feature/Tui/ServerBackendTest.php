<?php

declare(strict_types=1);

use App\Tui\ServerBackend;

it('reads the events the server pushes, without blocking', function () {
    useTemporaryHome();
    startServer();
    $backend = new ServerBackend;

    expect($backend->events())->toBe([]);

    serverClient()->call('message.post', ['type' => 'FYI', 'tldr' => 'Staging is down until 14:00']);

    $events = [];
    $until = microtime(true) + 3;
    while ($events === [] && microtime(true) < $until) {
        usleep(20_000);
        $events = $backend->events();
    }

    expect(array_column($events, 'event'))->toContain('message.posted')
        ->and($backend->call('message.list')['items'][0]['tldr'])->toBe('Staging is down until 14:00');
});

it('keeps working when the server restarts', function () {
    useTemporaryHome();
    startServer();
    $backend = new ServerBackend;

    stopServers();
    startServer();

    $events = $backend->events();
    expect(array_column($events, 'event'))->toBe(['reconnected'])
        ->and($backend->call('bus.list')['buses'][0]['name'])->toBe('local');
});
