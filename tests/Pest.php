<?php

use App\Aibus\Bus\Storage\Database;
use App\Aibus\Client\BusClient;
use App\Aibus\Server\AibusService;
use Illuminate\Support\Facades\File;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Display\Buffer;
use PhpTui\Tui\Extension\Core\CoreExtension;
use PhpTui\Tui\Widget\Widget;
use PhpTui\Tui\Widget\WidgetRenderer\AggregateWidgetRenderer;
use PhpTui\Tui\Widget\WidgetRenderer\NullWidgetRenderer;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use TheVosCache\McpSuite\Abms\Version;
use TheVosCache\McpSuite\Common\Time\LocalTime;

uses(TestCase::class)->in('Feature');

/**
 * A temporary home with an open, empty bus database (only `local`).
 */
function useBusDatabase(): string
{
    $home = useTemporaryHome();
    Database::open();

    return $home;
}

/**
 * Render a php-tui widget to plain text, the way the terminal would show it.
 */
function renderWidget(Widget $widget, int $width = 140, int $height = 30): string
{
    $area = Area::fromScalars(0, 0, $width, $height);
    $buffer = Buffer::empty($area);
    (new AggregateWidgetRenderer((new CoreExtension)->widgetRenderers()))
        ->render(new NullWidgetRenderer, $widget, $buffer, $area);

    return $buffer->toString();
}

/**
 * Point aibus at an empty temporary home. The directory is removed after the test.
 */
function useTemporaryHome(): string
{
    $home = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aibus-test-'.bin2hex(random_bytes(4));
    mkdir($home, 0700, true);

    // Not what the .env of this checkout has: that is how its user likes the screen.
    config(['aibus.home' => $home, 'aibus.tui_items' => 'table']);

    test()->temporaryHome = $home;

    return $home;
}

/**
 * Start `aibus serve:start` as a real process on the temporary home, and wait until its socket is there. Stopped after the
 * test.
 */
function startServer(array $env = []): Process
{
    $process = new Process([PHP_BINARY, base_path('aibus'), 'serve:start'], base_path(), [
        'AIBUS_HOME' => config('aibus.home'),
        'AIBUS_PERSON' => 'matthijs',
        ...$env,
    ]);
    $process->setTimeout(null);
    $process->start();

    $socket = AibusService::socketFile();
    $until = microtime(true) + 10;
    $reachable = fn () => is_resource($stream = @stream_socket_client('unix://'.$socket, $errno, $error, 1)) && fclose($stream);
    while (! $reachable() && microtime(true) < $until && $process->isRunning()) {
        usleep(50_000);
    }
    if (! $reachable()) {
        throw new RuntimeException('aibus serve:start did not start: '.$process->getErrorOutput().$process->getOutput());
    }

    $GLOBALS['aibusServers'][] = $process;

    return $process;
}

/**
 * A client of the test server.
 *
 * @param  array<string, mixed>  $identity
 */
function serverClient(array $identity = ['client' => 'cli', 'name' => 'test']): BusClient
{
    return new BusClient($identity, autostart: false);
}

/**
 * A relay (API v1 over plain HTTP, backed by Tests\Support\FakeRelay) on a free local port. Stopped after the test.
 *
 * @return array{url: string, token: string, process: Process}
 */
function startFakeRelay(string $token = 'fake-relay-token-1234'): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    $state = config('aibus.home').DIRECTORY_SEPARATOR.'fake-relay.state';
    $process = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", base_path('tests/Support/fake-relay-router.php')], base_path(), [
        'FAKE_RELAY_STATE' => $state,
        'FAKE_RELAY_TOKEN' => $token,
    ]);
    $process->setTimeout(null);
    $process->start();

    $until = microtime(true) + 10;
    while (! is_resource($stream = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 1)) && microtime(true) < $until) {
        usleep(50_000);
    }
    if (! is_resource($stream)) {
        throw new RuntimeException('The fake relay did not start: '.$process->getErrorOutput());
    }
    fclose($stream);

    $GLOBALS['aibusServers'][] = $process;

    return ['url' => "http://127.0.0.1:{$port}", 'token' => $token, 'process' => $process];
}

/**
 * Moves a bus on the relay of startFakeRelay() to version 2 of the message standard, as its admin would.
 */
function moveFakeRelay(string $bus): void
{
    $state = config('aibus.home').DIRECTORY_SEPARATOR.'fake-relay.state';
    $relay = unserialize((string) file_get_contents($state));
    $relay->standard[$bus] = Version::V2;
    file_put_contents($state, serialize($relay));
}

/**
 * Stop every server the test started.
 */
function stopServers(): void
{
    foreach ($GLOBALS['aibusServers'] ?? [] as $process) {
        $process->stop(2, SIGTERM);
    }
    $GLOBALS['aibusServers'] = [];
}

afterEach(function () {
    stopServers();
    LocalTime::reset();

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
