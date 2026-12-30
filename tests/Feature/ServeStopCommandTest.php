<?php

use App\Aibus\Bus\BusException;
use App\Aibus\Server\AibusService;
use Symfony\Component\Process\Process;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
});

it('stops the running server and waits until it is gone', function () {
    $process = startServer();

    $this->artisan('serve:stop')->expectsOutputToContain('Stopped the aibus service.')->assertExitCode(0);

    expect($process->isRunning())->toBeFalse()
        ->and(AibusService::socketFile())->not->toBeFile();
});

it('says so when no server runs', function () {
    $this->artisan('serve:stop')->expectsOutputToContain('The aibus service is not running.')->assertExitCode(0);
});

it('succeeds before setup', function () {
    $home = test()->temporaryHome.'/never-set-up';
    $stop = new Process([PHP_BINARY, base_path('aibus'), 'serve:stop'], base_path(), ['AIBUS_HOME' => $home, 'AIBUS_SETUP_EXECUTED' => 'false']);
    $stop->mustRun();

    expect($stop->getOutput())->toContain('The aibus service is not running.');
});

it('stops the server also when launchd starts it again, and says so', function () {
    $process = startServer();
    mkdir(dirname(AibusService::launchAgentPlist()), 0755, true);
    file_put_contents(AibusService::launchAgentPlist(), '<plist/>');

    $this->artisan('serve:stop')->expectsOutputToContain('launchd starts it again. To end that: service:uninstall')->assertExitCode(0);

    expect($process->isRunning())->toBeFalse();
});

it('fails when the server does not stop', function () {
    $process = startServer();
    $process->signal(SIGSTOP);
    $this->app->instance(ServiceDefinition::class, new class extends ServiceDefinition
    {
        public function name(): string
        {
            return 'aibus';
        }

        public function socketPath(): string
        {
            return AibusService::socketFile();
        }

        public function apiVersion(): int
        {
            return AibusService::API;
        }

        public function version(): string
        {
            return '0.0.0';
        }

        public function clientKinds(): array
        {
            return [];
        }

        public function handlers(): array
        {
            return [];
        }

        public function stopTimeout(): float
        {
            return 1.5;
        }
    });

    try {
        $this->artisan('serve:stop')->expectsOutputToContain('still runs')->assertExitCode(1);
    } finally {
        $process->signal(SIGCONT);
    }
});

it('does not let an AI stop the server', function () {
    startServer();

    expect(fn () => serverClient(['client' => 'mcp', 'ai' => 'claude'])->call('server.stop'))
        ->toThrow(BusException::class, 'Only the user stops the server');
});
