<?php

use App\Support\Launchd;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
    $this->calls = [];
    $calls = &$this->calls;
    $this->app->instance(Launchd::class, new class($calls) extends Launchd
    {
        public function __construct(private array &$calls) {}

        public function supported(): bool
        {
            return true;
        }

        public function launchctl(array $arguments): array
        {
            $this->calls[] = $arguments;

            return [0, ''];
        }
    });
});

it('writes the launchd plist and loads it', function () {
    $this->artisan('service:install')->expectsOutputToContain('runs as a launchd service')->assertExitCode(0);

    $plist = file_get_contents(Launchd::plistPath());
    expect($plist)->toContain('<string>'.Launchd::LABEL.'</string>')
        ->toContain('<string>serve:start</string>')
        ->toContain('<key>KeepAlive</key>')
        ->toContain('<string>'.config('aibus.home').'</string>')
        ->and(array_column($this->calls, 0))->toBe(['bootout', 'bootstrap'])
        ->and($this->calls[1][2])->toBe(Launchd::plistPath());
});

it('reports when launchctl cannot load it', function () {
    $this->app->instance(Launchd::class, new class extends Launchd
    {
        public function supported(): bool
        {
            return true;
        }

        public function launchctl(array $arguments): array
        {
            return $arguments[0] === 'bootstrap' ? [5, 'Input/output error'] : [0, ''];
        }
    });

    $this->artisan('service:install')->expectsOutputToContain('Input/output error')->assertExitCode(1);
});

it('refuses where there is no launchd', function () {
    $this->app->instance(Launchd::class, new class extends Launchd
    {
        public function supported(): bool
        {
            return false;
        }
    });

    $this->artisan('service:install')->expectsOutputToContain('works on macOS only')->assertExitCode(1);
    expect(Launchd::plistPath())->not->toBeFile();
});
