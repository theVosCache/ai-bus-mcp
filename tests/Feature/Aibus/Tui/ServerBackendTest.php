<?php

declare(strict_types=1);

use App\Aibus\Tui\ServerBackend;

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

it('restarts the server and keeps reading its events', function () {
    useTemporaryHome();
    startServer();
    $backend = new ServerBackend;
    $before = $backend->call('status')['pid'];

    $backend->restartServer();

    expect($backend->call('status')['pid'])->not->toBe($before);

    serverClient()->call('message.post', ['type' => 'FYI', 'tldr' => 'After the restart']);
    $events = [];
    $until = microtime(true) + 3;
    while (! in_array('message.posted', array_column($events, 'event'), true) && microtime(true) < $until) {
        usleep(20_000);
        $events = [...$events, ...$backend->events()];
    }
    expect(array_column($events, 'event'))->toContain('message.posted');

    serverClient()->call('server.stop');
});
