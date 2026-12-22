<?php

use App\Aibus\Mcp\BusServer;
use App\Aibus\Mcp\Tools\AibusInfo;
use App\Aibus\Remote\ConnectLine;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Transport\FakeTransporter;

it('marks every tool as reading or writing', function () {
    $tools = (fn () => $this->tools)->call(app()->make(BusServer::class, ['transport' => new FakeTransporter]));

    expect($tools)->not->toBeEmpty();

    foreach ($tools as $tool) {
        expect((new ReflectionClass($tool))->getAttributes(IsReadOnly::class))->not->toBeEmpty("{$tool} needs #[IsReadOnly] or #[IsReadOnly(false)]");
    }
});

it('answers aibus_info with the version and data folder', function () {
    $home = useTemporaryHome();

    BusServer::tools()->assertRegistered(AibusInfo::class);
    BusServer::tool(AibusInfo::class)->assertOk()->assertSee("home: {$home}");
});

it('speaks only JSON-RPC on stdout and serves the tools through mcp:start bus', function () {
    $home = useTemporaryHome();

    [$replies, $exit] = callThroughMcp(
        [['aibus_info', []]],
        extra: [['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list']],
    );

    expect($exit)->toBe(0)
        ->and($replies)->toHaveCount(3)->each->not->toBeNull()
        ->and($replies[0]['result']['serverInfo']['name'])->toBe('bus')
        ->and($replies[0]['result']['instructions'])->toContain('aibus_info')
        ->and(array_column($replies[1]['result']['tools'], 'name'))->toContain('aibus_info', 'bus_post', 'bus_watch')
        ->and($replies[1]['result']['tools'][0]['annotations']['readOnlyHint'])->toBeTrue()
        ->and($replies[2]['result']['content'][0]['text'])->toContain("home: {$home}");
});

it('returns the standard through bus_standard', function () {
    useTemporaryHome();

    [$replies] = callThroughMcp([['bus_standard', []], ['bus_standard', ['version' => 1]], ['bus_standard', ['version' => 9]], ['bus_standard', ['version' => null]]]);

    expect($replies[1]['result']['content'][0]['text'])->toContain('The AI Bus Messaging Standard (ABMS), version 2')
        ->toContain('# CLAIM')
        ->and($replies[2]['result']['content'][0]['text'])->toContain('The aibus message standard, version 1')
        ->and($replies[3]['result'])->toMatchArray(['isError' => true])
        ->and($replies[4]['result']['content'][0]['text'])->toBe($replies[1]['result']['content'][0]['text']);
});

it('serves the aibus skill and the standard over MCP, before any session', function () {
    useTemporaryHome();

    [$replies, $exit] = callThroughMcp([], extra: [
        ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'skills/list'],
        ['jsonrpc' => '2.0', 'id' => 'get', 'method' => 'skills/get', 'params' => ['uri' => 'skill://aibus/SKILL.md']],
        ['jsonrpc' => '2.0', 'id' => 'skill', 'method' => 'resources/read', 'params' => ['uri' => 'skill://aibus/SKILL.md']],
        ['jsonrpc' => '2.0', 'id' => 'task', 'method' => 'resources/read', 'params' => ['uri' => 'skill://aibus/standard/v2/types/task.md']],
    ]);
    $byId = array_column($replies, null, 'id');
    $files = array_column($byId['get']['result']['skill']['resources'], 'uri');
    $skill = $byId['skill']['result']['contents'][0]['text'];

    expect($exit)->toBe(0)
        ->and($byId[0]['result']['capabilities']['extensions'])->toHaveKey('io.modelcontextprotocol/skills')
        ->and($byId[0]['result']['instructions'])->toContain('skill://aibus/SKILL.md')
        ->and(array_column($byId['list']['result']['skills'], 'uri'))->toBe(['skill://aibus/SKILL.md'])
        ->and($files)->toHaveCount(38)->toContain('skill://aibus/SKILL.md', 'skill://aibus/standard/v1/README.md', 'skill://aibus/standard/v2/README.md')
        ->and($skill)->toStartWith("---\nname: aibus\n")->toContain('`bus_post`', 'standard/v2/ (files of this skill)')
        ->and($byId['task']['result']['contents'][0]['text'])->toBe(file_get_contents(base_path('resources/standard/v2/types/task.md')));
});

it('adds a bus through bus_add, and a remote bus that waits for the token the user gives', function () {
    useTemporaryHome();
    startServer();
    $busLine = ConnectLine::make('relay', ['url' => 'https://relay.example.com', 'bus' => 'team']);
    $tokenLine = ConnectLine::make('relay', ['url' => 'https://relay.example.com', 'token' => 'secret-token-1234']);

    [$replies] = callThroughMcp([
        ['bus_session', ['agent' => 'claude@matthijs']],
        ['bus_add', ['name' => 'side']],
        ['bus_add', ['name' => 'team', 'connect' => $busLine]],
        ['bus_add', ['name' => 'other', 'connect' => $tokenLine]],
        ['bus_remote', ['bus' => 'team', 'settings' => ['bus' => 'team-room']]],
    ], client: 'some-client');

    $text = fn (int $index) => $replies[$index]['result']['content'][0]['text'];
    expect($text(2))->toContain('"side"')
        ->and(json_decode($text(3), true)['command'])->toBe('aibus bus:remote team --change=token')
        ->and($replies[4]['result']['isError'])->toBeTrue()
        ->and($text(4))->toContain('never goes through an agent')->not->toContain('secret-token-1234')
        ->and(json_decode($text(5), true)['settings'])->toBe(['url' => 'https://relay.example.com', 'bus' => 'team-room'])
        ->and(array_column(serverClient()->call('bus.list')['buses'], 'name'))->toBe(['local', 'side', 'team']);
});
