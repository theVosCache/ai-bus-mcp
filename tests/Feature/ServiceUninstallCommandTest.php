<?php

use App\Support\Launchd;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
    $this->app->instance(Launchd::class, new class extends Launchd
    {
        public function supported(): bool
        {
            return true;
        }

        public function launchctl(array $arguments): array
        {
            return [0, ''];
        }
    });
});

it('removes the service', function () {
    $this->artisan('service:install')->assertExitCode(0);
    $this->artisan('service:uninstall')->expectsOutputToContain('Removed the launchd service')->assertExitCode(0);

    expect(Launchd::plistPath())->not->toBeFile();

    $this->artisan('service:uninstall')->expectsOutputToContain('was not installed')->assertExitCode(0);
});
