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
