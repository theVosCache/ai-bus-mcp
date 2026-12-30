<?php

declare(strict_types=1);

use App\Aibus\Support\ShellEnvironment;

afterEach(function () {
    putenv('AIBUS_FROM_FILE');
});

it('starts a process without what the .env added, and puts it back', function () {
    // The app is booted, so the environment of the start is remembered; this comes later, as from a .env.
    putenv('AIBUS_FROM_FILE=old');
    $person = getenv('AIBUS_PERSON');
    $seen = null;

    ShellEnvironment::during(function () use (&$seen): void {
        $seen = [(string) shell_exec('printf %s "${AIBUS_FROM_FILE-none}"'), (string) shell_exec('printf %s "$AIBUS_PERSON"')];
    });

    expect($seen)->toBe(['none', $person])
        ->and(getenv('AIBUS_FROM_FILE'))->toBe('old');
});

it('puts the environment back when the start fails', function () {
    putenv('AIBUS_FROM_FILE=old');

    expect(fn () => ShellEnvironment::during(fn () => throw new RuntimeException('no')))->toThrow(RuntimeException::class)
        ->and(getenv('AIBUS_FROM_FILE'))->toBe('old');
});
