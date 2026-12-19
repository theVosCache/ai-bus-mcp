<?php

declare(strict_types=1);

namespace App\Console;

use LaravelZero\Framework\Kernel as BaseKernel;
use TheVosCache\McpSuite\Common\Console\GuardsSetup;

/**
 * Laravel Zero's kernel, refusing every command until `aibus setup` succeeded (AIBUS_SETUP_EXECUTED=true in the .env
 * it writes), except setup and the commands that change nothing (App\Aibus\Lifecycle\AibusSetup). The refusal goes to
 * stderr: the stdout of `aibus mcp:start bus` is the MCP protocol.
 */
final class Kernel extends BaseKernel
{
    use GuardsSetup;
}
