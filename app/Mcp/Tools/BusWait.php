<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\BusConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_wait')]
#[Description('Waits up to 50 seconds for something new for this session on the buses it watches; returns the ids only (read them with bus_inbox). For a long wait run the aibus wait command from bus_watch in the background instead.')]
#[IsReadOnly]
class BusWait extends BusTool
{
    public const MAX_SECONDS = 50;

    public function handle(Request $request): Response
    {
        $seconds = max(1, min(self::MAX_SECONDS, (int) ($request->get('seconds') ?? self::MAX_SECONDS)));
        $hello = app(BusConnection::class)->hello();
        $session = (string) ($request->get('session') ?? $hello['session'] ?? '');

        return $this->call('wait', ['session' => $session, 'timeout' => $seconds], $seconds + 10);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'seconds' => $schema->integer()->description('How long to wait at most, 1-50 (default 50).'),
            'session' => $schema->string()->description('The session id from bus_session, when this MCP process is shared between chats.'),
        ];
    }
}
