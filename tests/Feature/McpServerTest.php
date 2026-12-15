<?php

use App\Mcp\Servers\BusServer;
use App\Mcp\Tools\AibusInfo;
use App\Remote\ConnectLine;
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

    [$replies] = callThroughMcp([['bus_standard', []]]);

    expect($replies[1]['result']['content'][0]['text'])->toContain('The aibus message standard, version 1')
        ->toContain('# CLAIM');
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
