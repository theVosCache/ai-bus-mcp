<?php

use App\Aibus\Server\AibusService;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->home = useTemporaryHome().'/data';
    config(['aibus.home' => $this->home]);
    $this->env = test()->temporaryHome.'/.env';
    app()->instance('mcp-suite-common.env_file', $this->env);
});

afterEach(function () {
    if (file_exists(AibusService::socketFile())) {
        try {
            serverClient()->call('server.stop');
        } catch (Throwable) {
        }
    }
});

it('creates the home folder, asks the settings, saves them and starts the server with the database ready', function () {
    file_put_contents($this->env, "# my notes\nAIBUS_RATE_PER_HOUR=10\n# AIBUS_PERSON=\nOTHER=kept\n");

    $this->artisan('setup')
        ->expectsQuestion('Your name in agent ids, the <user> in claude@<user> (on a relay: your handle there)', 'Matthijs')
        ->expectsQuestion('Remove closed items after this many days', '14')
        ->expectsQuestion('Sync buses on a remote every this many seconds', '20')
        ->expectsOutputToContain("Home folder: {$this->home}")
        ->expectsOutputToContain('the database is ready (schema step 4 of 4)')
        ->expectsOutputToContain('aibus is set up.')
        ->expectsOutputToContain('aibus skill:install')
        ->assertExitCode(0);

    expect(file_get_contents($this->env))->toBe("# my notes\nAIBUS_RATE_PER_HOUR=10\nAIBUS_PERSON=matthijs\nOTHER=kept\nAIBUS_RETENTION_DAYS=14\nAIBUS_REMOTE_INTERVAL=20\nAIBUS_TUI_ITEMS=cards\nAIBUS_SETUP_EXECUTED=true\n")
        ->and(substr(sprintf('%o', fileperms($this->env)), -4))->toBe('0600')
        ->and(substr(sprintf('%o', fileperms($this->home)), -4))->toBe('0700')
        ->and(serverClient()->call('status')['schema'])->toBe(4);
});

it('takes the settings as options and restarts a running server', function () {
    mkdir($this->home, 0700, true);
    startServer();
    $before = serverClient()->call('status')['pid'];

    $this->artisan('setup --person=anna --retention-days=30 --remote-interval=15')
        ->expectsConfirmation('The aibus server runs with the old settings. Restart it now? Agents reconnect by themselves.', 'yes')
        ->expectsOutputToContain('the database is ready')
        ->assertExitCode(0);

    expect(serverClient()->call('status')['pid'])->not->toBe($before)
        ->and(file_get_contents($this->env))->toContain('AIBUS_PERSON=anna');

    $this->artisan('setup --person=anna --retention-days=30 --remote-interval=15')
        ->expectsConfirmation('The aibus server runs with the old settings. Restart it now? Agents reconnect by themselves.', 'no')
        ->expectsOutputToContain('keeps the old settings')
        ->assertExitCode(0);
});

it('starts with cards in the TUI for who is new, and leaves the table for who already has a bus', function () {
    $this->artisan('setup --no-interaction')->assertExitCode(0);
    expect(file_get_contents($this->env))->toContain("AIBUS_TUI_ITEMS=cards\n");

    // The same data, set up by an aibus that did not have the choice.
    file_put_contents($this->env, "AIBUS_PERSON=anna\nAIBUS_SETUP_EXECUTED=true\n");
    $this->artisan('setup --person=anna --retention-days=30 --remote-interval=15')
        ->expectsConfirmation('The aibus server runs with the old settings. Restart it now? Agents reconnect by themselves.', 'yes')
        ->assertExitCode(0);
    expect(file_get_contents($this->env))->not->toContain('AIBUS_TUI_ITEMS');
});

it('keeps settings it does not ask when run again', function () {
    file_put_contents($this->env, "AIBUS_PERSON=anna\nAIBUS_TIMEZONE=Europe/Amsterdam\n");

    $this->artisan('setup --no-interaction')->assertExitCode(0);

    expect(file_get_contents($this->env))->toContain("AIBUS_PERSON=anna\nAIBUS_TIMEZONE=Europe/Amsterdam\n")
        ->and(file_get_contents($this->env))->toContain('AIBUS_SETUP_EXECUTED=true');
});

it('refuses a name that cannot be in an agent id, and saves nothing', function () {
    $this->artisan('setup --person="Not ok" --no-interaction')->expectsOutputToContain('cannot be the <user> in an agent id')->assertExitCode(1);
    $this->artisan('setup --person=user --no-interaction')->expectsOutputToContain('cannot be the <user>')->assertExitCode(1);

    expect(file_exists($this->env))->toBeFalse();
});

it('lets nothing but setup and help run before setup succeeded', function () {
    $run = function (array $arguments) {
        $process = new Process([PHP_BINARY, base_path('aibus'), ...$arguments], base_path(), [
            'AIBUS_HOME' => $this->home,
            'AIBUS_SETUP_EXECUTED' => 'false',
        ]);
        $process->run();

        return $process;
    };

    foreach (['item:list', 'serve:start', 'tui', 'bus:add'] as $command) {
        $process = $run([$command]);
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('aibus is not set up yet. Run `aibus setup` first.');
    }
    expect($run(['list'])->getExitCode())->toBe(0)
        ->and($run(['--version'])->getExitCode())->toBe(0)
        ->and(is_dir($this->home))->toBeFalse();
});

it('tells an AI that aibus is not set up, on the MCP connection', function () {
    $process = new Process([PHP_BINARY, base_path('aibus'), 'mcp:start', 'bus'], base_path(), [
        'AIBUS_HOME' => $this->home,
        'AIBUS_SETUP_EXECUTED' => 'false',
    ]);
    $process->setInput(implode("\n", array_map('json_encode', [
        ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'claude-code', 'version' => '1']]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bus_buses', 'arguments' => new stdClass]],
    ]))."\n");
    $process->run();

    expect($process->getOutput())->toContain('aibus is not set up yet: ask your user to run `aibus setup`.')
        ->and(file_exists(AibusService::socketFile()))->toBeFalse();
});
