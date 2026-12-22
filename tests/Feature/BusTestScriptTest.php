<?php

declare(strict_types=1);

use Tests\Support\BusTestScript;
use Tests\Support\McpProcess;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\V2\TypeRules;

/**
 * Runs the bus test of docs/bus-test.md as two AIs would: two MCP processes, and a second session for role C.
 *
 * @param  list<int>|null  $parts
 * @return list<string> what went wrong
 */
function runBusTest(?array $parts = null, string $bus = 'local'): array
{
    $a = new McpProcess('claude-code', config('aibus.home'));
    $b = new McpProcess('codex-mcp-client', config('aibus.home'));
    $c = $a->tool('bus_session', ['agent' => 'tester@matthijs'])['session'];
    try {
        return (new BusTestScript(fn (string $role, string $tool, array $arguments) => match ($role) {
            'A' => $a->tool($tool, $arguments),
            'B' => $b->tool($tool, $arguments),
            'C' => $a->tool($tool, [...$arguments, 'session' => $c]),
        }, ['A' => 'claude@matthijs', 'B' => 'codex@matthijs', 'C' => 'tester@matthijs'], $bus))->run($parts);
    } finally {
        $a->stop();
        $b->stop();
    }
}

beforeEach(function () {
    useTemporaryHome();
    // The bus test posts more than the 30 messages an hour an agent may.
    startServer(['AIBUS_RATE_PER_HOUR' => '500']);
});

it('gets the answers the bus test expects, also a second time on the same bus, and leaves nothing open', function () {
    expect(runBusTest())->toBe([])->and(runBusTest())->toBe([])
        ->and(serverClient()->call('message.list')['items'])->toBe([]);

    $sent = array_column(serverClient()->call('history', ['limit' => 1000])['events'], 'type');
    foreach (array_filter(MessageType::cases(), TypeRules::exists(...)) as $type) {
        expect($sent)->toContain($type->value);
    }
});

it('runs one part on its own, on another bus', function (int $part) {
    serverClient()->call('bus.add', ['name' => 'side']);

    expect(runBusTest([$part], 'side'))->toBe([])
        ->and(serverClient()->call('message.list', ['bus' => 'side'])['items'])->toBe([]);
})->with([4, 7]);

it('is what docs/bus-test.md says', function () {
    $file = base_path('docs/bus-test.md');
    [$before, $rest] = explode("<!-- steps -->\n", (string) file_get_contents($file), 2);
    [$steps, $after] = explode("<!-- /steps -->\n", $rest, 2);
    if (getenv('WRITE_BUS_TEST') === '1') {
        file_put_contents($file, "{$before}<!-- steps -->\n".BusTestScript::markdown()."<!-- /steps -->\n{$after}");
        $steps = BusTestScript::markdown();
    }

    expect($steps)->toBe(BusTestScript::markdown());
});
