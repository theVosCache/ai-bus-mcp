<?php

declare(strict_types=1);

use App\Aibus\Aibus;
use App\Console\Kernel;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use LaravelZero\Framework\Application;
use TheVosCache\McpSuite\Common\Home\PharEnvironment;

$app = Application::configure(basePath: dirname(__DIR__))->create();

// The built PHAR reads its .env from the home (~/.ai-bus, or AIBUS_HOME); a checkout reads its own.
PharEnvironment::apply($app, Aibus::tool());

// Commands run only after `aibus setup` succeeded (App\Console\Kernel).
$app->singleton(KernelContract::class, Kernel::class);

return $app;
