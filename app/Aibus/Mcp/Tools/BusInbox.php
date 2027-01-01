<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_inbox')]
#[Description('What is there for you: open items addressed to you or to anyone (a PR only while it needs reviewers), and your own items or tasks and review places you hold where someone wrote since you last looked (marked new). An open PR says how far its `review` is; with status approved it has enough approvals. Without bus: every bus. Ask your user before acting on an item; call bus_seen when handled.')]
#[IsReadOnly]
class BusInbox extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('inbox', $request->only(['bus', 'session']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bus' => $schema->string()->description('One bus; every bus when left out.'),
            'session' => $schema->string()->description('The session id from bus_session, when this MCP process is shared between chats.'),
        ];
    }
}
