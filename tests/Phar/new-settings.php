<?php

declare(strict_types=1);

/**
 * Checks with a built PHAR that a server always starts with the settings that are in the .env now, whoever starts it:
 * `aibus setup` that just saved them, or an AI session that was open before they changed. A checkout reads its own
 * .env, so Pest cannot test this with real processes.
 *
 *   php tests/Phar/new-settings.php builds/aibus
 *
 * It works in a temporary folder, with a temporary home for each case.
 */
$phar = realpath($argv[1] ?? '') ?: exit("Usage: php tests/Phar/new-settings.php <aibus PHAR>\n");
$root = sys_get_temp_dir().'/aib-'.bin2hex(random_bytes(3));
$failed = 0;

$case = function (string $name, int $expected, callable $change, array $shell = [], string $home = 'data') use ($phar, $root, &$failed): void {
    static $number = 0;
    // Short names: a socket path has room for about 100 characters.
    $folder = $root.'/'.$number++;
    mkdir("{$folder}/data", 0700, true);
    // Only what a shell has: no setting of the test's own surroundings.
    $environment = [...array_filter(getenv(), fn (string $key): bool => ! str_starts_with($key, 'AIBUS_'), ARRAY_FILTER_USE_KEY), 'HOME' => $folder, 'AIBUS_HOME' => "{$folder}/data", ...$shell];
    $run = function (string ...$arguments) use ($phar, $folder, &$environment): string {
        $process = proc_open([PHP_BINARY, $phar, ...$arguments], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $folder, $environment);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);

        return $output;
    };
    $setup = fn (int $days): string => $run('setup', '--person=tester', "--retention-days={$days}", '--no-interaction');

    $setup(30);
    $change($run, $setup, $folder, $environment);
    // The server of the case's home, whatever its .env says.
    $environment['AIBUS_HOME'] = "{$folder}/{$home}";
    $environment['AIBUS_SETUP_EXECUTED'] = 'true';
    $status = json_decode($run('serve:status', '--json'), true);
    $days = $status['prune']['days'] ?? null;
    $works = $days === $expected;
    $failed += $works ? 0 : 1;
    echo $works ? 'ok     ' : 'FAILED ', $name, $works ? '' : ': the server keeps items '.json_encode($days)." days, not {$expected}", "\n";
    $run('serve:stop');
};

$case('setup, while the server is stopped', 20, function (callable $run, callable $setup): void {
    $run('serve:stop');
    $setup(20);
});

$case('setup, while the server runs', 20, function (callable $run, callable $setup): void {
    $setup(20);
});

$case('an AI session from before the change starts the server', 20, function (callable $run, callable $setup, string $folder, array $environment) use ($phar): void {
    $session = proc_open([PHP_BINARY, $phar, 'mcp:start', 'bus'], [['pipe', 'r'], ['pipe', 'w'], ['file', "{$folder}/errors", 'w']], $pipes, $folder, $environment);
    $ask = function (string $method, array $params) use ($pipes): string {
        static $id = 0;
        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => (object) $params])."\n");
        $read = [$pipes[1]];
        $none = null;

        return stream_select($read, $none, $none, 20) === 1 ? (string) fgets($pipes[1]) : '';
    };
    $ask('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude-code', 'version' => '1']]);
    $ask('tools/call', ['name' => 'bus_buses', 'arguments' => (object) []]);
    $setup(20);
    $run('serve:stop');
    $ask('tools/call', ['name' => 'bus_buses', 'arguments' => (object) []]);
    array_map(fclose(...), $pipes);
    proc_close($session);
});

$case('a setting in the shell still wins from the .env', 7, function (callable $run, callable $setup): void {
    $run('serve:stop');
    $setup(20);
}, ['AIBUS_RETENTION_DAYS' => '7']);

// The settings are in ~/.ai-bus/.env, which puts the data in other/; that folder has a .env of its own, which does not count.
$moved = fn (array ...$commands): callable => function (callable $run, callable $setup, string $folder, array $environment) use ($phar, $commands): void {
    $run('serve:stop');
    unset($environment['AIBUS_HOME']);
    mkdir("{$folder}/.ai-bus", 0700);
    mkdir("{$folder}/other", 0700);
    file_put_contents("{$folder}/.ai-bus/.env", "AIBUS_PERSON=tester\nAIBUS_RETENTION_DAYS=30\nAIBUS_HOME={$folder}/other\nAIBUS_SETUP_EXECUTED=true\n");
    file_put_contents("{$folder}/other/.env", "AIBUS_RETENTION_DAYS=11\n");
    foreach ($commands as $arguments) {
        proc_close(proc_open([PHP_BINARY, $phar, ...$arguments], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $folder, $environment));
    }
};
$case('a command, with AIBUS_HOME in the .env', 30, $moved(['bus:list']), home: 'other');
$case('setup, with AIBUS_HOME in the .env', 20, $moved(['bus:list'], ['setup', '--person=tester', '--retention-days=20', '--no-interaction']), home: 'other');

exec('rm -rf '.escapeshellarg($root));
exit($failed === 0 ? 0 : 1);
