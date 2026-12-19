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

it('removes the service', function () {
    $this->artisan('service:install')->assertExitCode(0);

    $this->artisan('service:uninstall')->expectsOutputToContain('launchd no longer runs the aibus service')->assertExitCode(0);

    expect(AibusService::launchAgentPlist())->not->toBeFile()
        ->and(array_column($this->launchctl->calls, 0))->toContain('bootout');
});
