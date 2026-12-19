<?php

namespace App\Providers;

use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Mcp\BusConnection;
use App\Aibus\Remote\RemoteSync;
use App\Aibus\RemoteDrivers\RemoteDrivers;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(BusRegistry::class);
        $this->app->singleton(BusStore::class);
        $this->app->singleton(BusConnection::class);
        $this->app->singleton(RemoteDrivers::class);
        $this->app->singleton(RemoteSync::class);
    }
}
