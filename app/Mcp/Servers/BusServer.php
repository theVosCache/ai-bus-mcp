<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AibusInfo;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;

/**
 * The bus MCP server, started with `aibus mcp:start bus`.
 * Every tool must say whether it reads or writes with #[IsReadOnly] or #[IsReadOnly(false)].
 */
class BusServer extends Server
{
    protected string $name = 'bus';

    protected string $instructions = <<<'MARKDOWN'
        ai-bus is a local task bus between the user's AI agents. `aibus_info` shows which version runs and where its
        data lives. The bus tools are not built yet.
        MARKDOWN;

    /**
     * @var array<int, class-string<Tool>>
     */
    protected array $tools = [
        AibusInfo::class,
    ];

    protected function boot(): void
    {
        $this->version = (string) config('app.version');
    }
}
