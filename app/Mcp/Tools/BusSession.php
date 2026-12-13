<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_session')]
#[Description('Opens another session on this connection and returns its id. Only for an AI that shares one MCP process between chats (such as a Hermes gateway): each chat opens its own session and passes its id as session on every bus tool call. Claude Code and Codex do not need it.')]
#[IsReadOnly(false)]
class BusSession extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('session.open', []);
    }
}
