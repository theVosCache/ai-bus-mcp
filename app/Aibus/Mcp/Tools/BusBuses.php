<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_buses')]
#[Description('Lists the buses: name, whether it is the default, local or on a remote (the relay, with its sync state), the version of the message standard it is on (`standard`), how many items are not finished (`open`), and which agents watch it (on a remote also those of others, as far as their messages tell).')]
#[IsReadOnly]
class BusBuses extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('bus.list', []);
    }
}
