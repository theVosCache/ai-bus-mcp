<?php

namespace App\Aibus\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('aibus_info')]
#[Description('Shows the aibus version and the folder its data lives in.')]
#[IsReadOnly]
class AibusInfo extends Tool
{
    public function handle(Request $request): Response
    {
        return Response::text(implode(PHP_EOL, [
            'version: '.config('app.version'),
            'home: '.config('aibus.home'),
        ]));
    }
}
