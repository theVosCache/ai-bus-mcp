<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Methods;

use App\Aibus\Mcp\BusConnection;
use Laravel\Mcp\Server\Methods\Initialize;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * The MCP handshake, plus remembering which client this is (clientInfo.name): that decides which AI the session is.
 */
class RecordingInitialize extends Initialize
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $name = $request->params['clientInfo']['name'] ?? null;
        resolve(BusConnection::class)->setClientName(is_string($name) ? $name : null);

        return parent::handle($request, $context);
    }
}
