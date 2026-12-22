<?php

declare(strict_types=1);

// The shared parts come from the packages: aibus holds no copy of them any more.
it('holds no copy of package code', function () {
    $copies = ['Server/Server.php', 'Server/Connection.php', 'Server/Deferred.php', 'Server/Timers.php', 'Server/LoopTimers.php',
        'Server/ManualTimers.php', 'Client/ServerClient.php', 'Client/ConnectionLost.php', 'Support/Launchd.php', 'Support/AtomicFile.php',
        'Updater/GithubReleaseStrategy.php', 'Commands/SetupCommand.php', 'Commands/SelfUpdateCommand.php', 'Commands/ServeStartCommand.php',
        'Commands/ServiceInstallCommand.php', 'Commands/ServiceUninstallCommand.php',
        'Tui/TerminalRunner.php', 'Tui/Theme.php', 'Tui/StatusMessage.php', 'Tui/TickResult.php', 'Tui/TextInput.php', 'Tui/BusScreen.php'];
    $app = dirname(__DIR__, 2).'/app';
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach ($copies as $copy) {
            if (str_ends_with($file->getPathname(), '/'.$copy)) {
                $found[] = substr($file->getPathname(), strlen($app) + 1);
            }
        }
    }

    expect($found)->toBe([]);
});

it('takes the message standard from the ABMS package, without reading or writing messages itself', function () {
    $app = dirname(__DIR__, 2).'/app';
    expect(is_dir($app.'/Aibus/Standard'))->toBeFalse();

    $copies = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
        // What every reader and writer of the standard has: the signature.
        if (str_contains((string) file_get_contents($file->getPathname()), 'SIGNED BY: ')) {
            $copies[] = $file->getPathname();
        }
    }

    expect($copies)->toBe([]);
});

it('leaves the tests of the shared packages out of the PHAR', function () {
    $root = dirname(__DIR__, 2);
    $box = json_decode((string) file_get_contents($root.'/box.json'), true);
    $tests = array_map(fn (string $path) => substr($path, strlen($root.'/vendor/')), glob($root.'/vendor/thevoscache/*/tests', GLOB_ONLYDIR));

    expect($box['finder'][0]['exclude'] ?? [])->toEqualCanonicalizing($tests);
});
