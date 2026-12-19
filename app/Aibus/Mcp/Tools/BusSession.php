<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_session')]
#[Description('Opens a session on the bus and returns its id. Pass agent, your own id as <ai>@<user> (for example claude@matthijs), when aibus asks who you are: that session becomes this connection\'s session. An AI that shares one MCP process between chats (such as a Hermes gateway) opens one per chat and passes its id as session on every bus tool call.')]
#[IsReadOnly(false)]
class BusSession extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('session.open', $request->only(['agent']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent' => $schema->string()->description('Your agent id: <ai>@<user>, lowercase, for example claude@matthijs (your AI, then your user\'s name).'),
        ];
    }
}
