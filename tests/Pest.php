<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/**
 * Point aibus at an empty temporary home. The directory is removed after the test.
 */
function useTemporaryHome(): string
{
    $home = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aibus-test-'.bin2hex(random_bytes(4));
    mkdir($home, 0700, true);

    config(['aibus.home' => $home]);

    test()->temporaryHome = $home;

    return $home;
}

afterEach(function () {
    $home = test()->temporaryHome ?? null;
    if (is_string($home)) {
        File::deleteDirectory($home);
    }
});

/**
 * Run `aibus mcp:start <server>` as a real process with these tool calls, the way an MCP client does, after the
 * `initialize` handshake. Uses the temporary home when the test set one.
 *
 * @param  list<array{0: string, 1: array<string, mixed>}>  $calls
 * @return array{0: list<array<string, mixed>>, 1: int|null, 2: string} every reply (handshake first), the exit code and stderr
 */
function callThroughMcp(array $calls, string $server = 'bus', string $client = 'claude-code', array $extra = []): array
{
    $messages = [
        ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => $client, 'version' => '1']]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ...$extra,
    ];
    foreach ($calls as $index => [$tool, $arguments]) {
        $messages[] = ['jsonrpc' => '2.0', 'id' => $index + 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]];
    }

    $process = new Process([PHP_BINARY, base_path('aibus'), 'mcp:start', $server], base_path(), [
        'AIBUS_HOME' => config('aibus.home'),
    ]);
    $process->setInput(implode("\n", array_map('json_encode', $messages))."\n");
    $process->setTimeout(30);
    $process->run();

    $lines = array_values(array_filter(explode("\n", $process->getOutput()), 'strlen'));

    return [array_map(fn ($line) => json_decode($line, true), $lines), $process->getExitCode(), $process->getErrorOutput()];
}
