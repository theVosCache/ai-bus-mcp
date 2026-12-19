<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use App\Aibus\Skill\Standard;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_standard')]
#[Description('Returns the aibus message standard (v1): the shape of a message, every type, which replies a thread allows. Read it before your first post when the aibus skill is not installed.')]
#[IsReadOnly]
class BusStandard extends Tool
{
    public function handle(Request $request): Response
    {
        return Response::text(Standard::text());
    }
}
