<?php

declare(strict_types=1);

namespace App\Aibus\Server;

use TheVosCache\McpSuite\Abms\AgentId;

/**
 * One AI session on the server. An MCP connection has a default session and may open more (`bus_session`, for an
 * AI that shares one MCP process between chats). Kept in memory only.
 */
final class Session
{
    /** @var array<string, int> the buses it watches, with the last event the doorbell has told it about */
    public array $watching = [];

    public function __construct(
        public readonly string $id,
        public readonly int $connection,
        public readonly AgentId $agent,
    ) {}
}
