<?php

declare(strict_types=1);

use App\Aibus\Server\AibusService;
use Tests\Support\FakeLaunchctl;
use TheVosCache\McpSuite\Service\Launchd\Launchctl;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
    $this->launchctl = new FakeLaunchctl;
    $this->app->instance(Launchctl::class, $this->launchctl);
});

it('writes the launchd plist running serve:start and loads it', function () {
    $this->artisan('service:install')->expectsOutputToContain('launchd keeps the aibus service running')->assertExitCode(0);

    $plist = (string) file_get_contents(AibusService::launchAgentPlist());
    expect(AibusService::launchAgentPlist())->toEndWith('/user/Library/LaunchAgents/nl.thevoscache.aibus.plist')
        ->and($plist)->toContain('<string>nl.thevoscache.aibus</string>')
        ->toContain('<string>serve:start</string>')
        ->toContain('<key>KeepAlive</key>')
        ->toContain('<string>'.config('aibus.home').'</string>')
        ->and(array_column($this->launchctl->calls, 0))->toContain('bootstrap');
});

it('reports when launchctl cannot load it', function () {
    $this->app->instance(Launchctl::class, new FakeLaunchctl(5, 'Input/output error'));

    $this->artisan('service:install')->expectsOutputToContain('Input/output error')->assertExitCode(1);
});
