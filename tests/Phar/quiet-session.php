<?php

declare(strict_types=1);

/**
 * Checks with a built PHAR that an open AI session (`aibus mcp:start bus`) goes on after its PHAR is removed or
 * replaced, as an update does, also when it did nothing yet. Pest cannot test this: a checkout has no PHAR.
 *
 *   php tests/Phar/quiet-session.php builds/aibus
 *
 * It works on copies of the PHAR in a temporary folder, with a temporary home for each case.
 */
$phar = realpath($argv[1] ?? '') ?: exit("Usage: php tests/Phar/quiet-session.php <aibus PHAR>\n");
$root = sys_get_temp_dir().'/aib-'.bin2hex(random_bytes(3));

$run = function (string $folder, string $command): array {
    $environment = 'HOME='.escapeshellarg($folder).' AIBUS_HOME='.escapeshellarg("{$folder}/data").' AIBUS_PERSON=tester AIBUS_SETUP_EXECUTED=true';
    exec("env {$environment} ".escapeshellarg(PHP_BINARY).' '.escapeshellarg("{$folder}/kept")." {$command} 2>&1", $output, $code);

    return [$code, implode(' ', $output)];
};

$ask = function (array $case, string $method, array $params = []): string {
    static $id = 0;
    @fwrite($case['pipes'][0], json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => (object) $params])."\n");
    $read = [$case['pipes'][1]];
    $none = null;

    return stream_select($read, $none, $none, 20) === 1 ? (string) fgets($case['pipes'][1]) : '';
};
$handshake = fn (array $case): string => $ask($case, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude-code', 'version' => '1']]);
$buses = fn (array $case): string => $ask($case, 'tools/call', ['name' => 'bus_buses', 'arguments' => (object) []]);

// What the session did before its PHAR went away: nothing at all, the handshake, or the handshake and one bus tool.
$cases = [];
foreach (['removed', 'replaced'] as $how) {
    foreach (['nothing', 'handshake', 'tool'] as $done) {
        // Short names: a socket path has room for about 100 characters.
        $folder = $root.'/'.count($cases);
        mkdir($folder, 0700, true);
        foreach (['aibus', 'kept'] as $copy) {
            copy($phar, "{$folder}/{$copy}");
            chmod("{$folder}/{$copy}", 0755);
        }
        $environment = [...getenv(), 'HOME' => $folder, 'AIBUS_HOME' => "{$folder}/data", 'AIBUS_PERSON' => 'tester', 'AIBUS_SETUP_EXECUTED' => 'true'];
        $process = proc_open([PHP_BINARY, "{$folder}/aibus", 'mcp:start', 'bus'], [['pipe', 'r'], ['pipe', 'w'], ['file', "{$folder}/errors", 'w']], $pipes, $folder, $environment);
        $cases[] = ['how' => $how, 'done' => $done, 'folder' => $folder, 'process' => $process, 'pipes' => $pipes];
    }
}

// Time to start, for the sessions that get no request first.
sleep(3);
foreach ($cases as $case) {
    $case['done'] === 'nothing' || $handshake($case);
    $case['done'] !== 'tool' || $buses($case);

    // Another file in its place, as a new version is: the old content is not at that path any more.
    unlink("{$case['folder']}/aibus");
    $case['how'] === 'removed' || file_put_contents("{$case['folder']}/aibus", "<?php // another version\n".str_repeat('x', 100_000));
}
// The service that a session started stops by itself.
sleep(6);

$failed = 0;
foreach ($cases as $case) {
    // The new version's service.
    [$code, $list] = $run($case['folder'], 'bus:list');
    $case['done'] !== 'nothing' || $handshake($case);
    $tools = $ask($case, 'tools/list');
    $answer = $buses($case);

    $works = $code === 0 && str_contains($tools, 'bus_post') && str_contains($answer, 'local') && ! str_contains($answer, '"isError":true');
    $failed += $works ? 0 : 1;
    echo $works ? 'ok     ' : 'FAILED ', "{$case['how']} after: {$case['done']}\n";
    if (! $works) {
        echo '  bus:list: ', substr($list, 0, 300), "\n  tools/list: ", substr($tools, 0, 200), "\n  bus_buses: ", substr($answer, 0, 300),
        "\n  errors: ", substr((string) file_get_contents("{$case['folder']}/errors"), 0, 300), "\n";
    }

    array_map(fclose(...), $case['pipes']);
    proc_close($case['process']);
    $run($case['folder'], 'serve:stop');
}

exec('rm -rf '.escapeshellarg($root));
exit($failed === 0 ? 0 : 1);
