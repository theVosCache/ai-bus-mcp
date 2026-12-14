<?php

namespace App\Providers;

use App\Bus\BusRegistry;
use App\Bus\BusStore;
use App\Mcp\BusConnection;
use App\Remote\RemoteDrivers;
use App\Remote\RemoteSync;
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
