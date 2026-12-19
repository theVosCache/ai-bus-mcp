<?php

declare(strict_types=1);

namespace App\Providers;

use App\Aibus\Aibus;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Lifecycle\AibusSetup;
use App\Aibus\Lifecycle\StopServiceAfterUpdate;
use App\Aibus\Mcp\BusConnection;
use App\Aibus\Remote\RemoteSync;
use App\Aibus\RemoteDrivers\RemoteDrivers;
use App\Aibus\Server\AibusService;
use App\Aibus\Server\BusState;
use App\Aibus\Server\RemoteAnswers;
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(Tool::class, Aibus::tool());
        $this->app->bind(SetupDefinition::class, AibusSetup::class);
        $this->app->bind(AfterUpdate::class, StopServiceAfterUpdate::class);

        $this->app->singleton(BusRegistry::class);
        $this->app->singleton(BusStore::class);
        $this->app->singleton(BusConnection::class);
        $this->app->singleton(RemoteDrivers::class);
        $this->app->singleton(RemoteSync::class);
        $this->app->singleton(BusState::class);
        $this->app->singleton(RemoteAnswers::class);
        $this->app->singleton(AibusService::class);
        $this->app->singleton(ServiceDefinition::class, fn (): AibusService => $this->app->make(AibusService::class));
        // The launchd agent goes in the user's own LaunchAgents folder (config aibus.user_home, so tests can move it).
        $this->app->bind('mcp-suite-service.agents_folder', fn (): string => rtrim((string) config('aibus.user_home'), DIRECTORY_SEPARATOR).'/Library/LaunchAgents');

        // The packages' home folder is config('aibus.home'): the same folder as before them (storage/ai-bus in a
        // checkout, ~/.ai-bus in the PHAR, AIBUS_HOME over both). After every provider booted, so it wins over the
        // common package's own.
        $this->app->booted(function (): void {
            $this->app->bind(HomeFolder::class, fn (): HomeFolder => new HomeFolder((string) config('aibus.home')));
        });
    }
}
