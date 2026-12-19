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
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;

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

        // The packages' home folder is config('aibus.home'): the same folder as before them (storage/ai-bus in a
        // checkout, ~/.ai-bus in the PHAR, AIBUS_HOME over both). After every provider booted, so it wins over the
        // common package's own.
        $this->app->booted(function (): void {
            $this->app->bind(HomeFolder::class, fn (): HomeFolder => new HomeFolder((string) config('aibus.home')));
        });
    }
}
