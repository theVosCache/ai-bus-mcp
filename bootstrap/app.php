<?php

declare(strict_types=1);

use App\Aibus\Aibus;
use App\Aibus\Lifecycle\LegacyEnvironment;
use App\Aibus\Support\ShellEnvironment;
use App\Console\Kernel;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use LaravelZero\Framework\Application;
use TheVosCache\McpSuite\Common\Home\PharEnvironment;
use TheVosCache\McpSuite\Common\Home\ToolHome;

// Before the .env is read: a server started from here gets this environment and reads the .env itself.
ShellEnvironment::remember();

$app = Application::configure(basePath: dirname(__DIR__))->create();

// The built PHAR reads its .env from the home (~/.ai-bus, or AIBUS_HOME); a checkout reads its own. A custom home
// without a .env yet reads the one aibus 0.4.0 kept in ~/.ai-bus (App\Aibus\Lifecycle\LegacyEnvironment).
$home = PharEnvironment::apply($app, Aibus::tool());
LegacyEnvironment::apply($app, $home, ToolHome::userHome(getenv()));

// Commands run only after `aibus setup` succeeded (App\Console\Kernel).
$app->singleton(KernelContract::class, Kernel::class);

return $app;
