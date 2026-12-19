<?php

declare(strict_types=1);

use App\Aibus\Lifecycle\LegacyEnvironment;
use LaravelZero\Framework\Application;

/**
 * aibus 0.4.0 kept its settings in ~/.ai-bus/.env also when AIBUS_HOME moved the data elsewhere. A PHAR on the
 * packages reads the .env from AIBUS_HOME: an upgrade must still find the old settings.
 */
beforeEach(function () {
    $this->user = sys_get_temp_dir().'/aibus-legacy-'.bin2hex(random_bytes(4));
    $this->home = $this->user.'/data';
    mkdir($this->user.'/.ai-bus', 0700, true);
    mkdir($this->home, 0700, true);
    $this->app = new Application($this->user);
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->user));
});

it('reads the settings from ~/.ai-bus/.env when a custom home has no .env yet, and lets setup write the home\'s own', function () {
    file_put_contents($this->user.'/.ai-bus/.env', "AIBUS_PERSON=matthijs\nAIBUS_SETUP_EXECUTED=true\n");

    expect(LegacyEnvironment::apply($this->app, $this->home, $this->user))->toBeTrue()
        ->and($this->app->environmentPath())->toBe($this->user.'/.ai-bus')
        ->and($this->app->make('mcp-suite-common.env_file'))->toBe($this->home.'/.env');
});

it('leaves a home that has its own .env alone', function () {
    file_put_contents($this->user.'/.ai-bus/.env', "AIBUS_PERSON=old\n");
    file_put_contents($this->home.'/.env', "AIBUS_PERSON=new\n");
    $this->app->useEnvironmentPath($this->home);

    expect(LegacyEnvironment::apply($this->app, $this->home, $this->user))->toBeFalse()
        ->and($this->app->environmentPath())->toBe($this->home);
});

it('does nothing for the default home or without an old .env', function () {
    $this->app->useEnvironmentPath($this->home);

    expect(LegacyEnvironment::apply($this->app, $this->home, $this->user))->toBeFalse()
        ->and(LegacyEnvironment::apply($this->app, $this->user.'/.ai-bus', $this->user))->toBeFalse()
        ->and(LegacyEnvironment::apply($this->app, null, $this->user))->toBeFalse()
        ->and($this->app->environmentPath())->toBe($this->home);
});
