<?php

beforeEach(function () {
    useTemporaryHome();
    startServer();
});

it('makes a bus the default', function () {
    serverClient()->call('bus.add', ['name' => 'second']);

    $this->artisan('bus:default second')->assertExitCode(0);

    expect(collect(serverClient()->call('bus.list')['buses'])->firstWhere('default', true)['name'])->toBe('second');
});
