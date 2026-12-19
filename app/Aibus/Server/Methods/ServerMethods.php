<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use TheVosCache\McpSuite\Service\Server\Call;

/**
 * server.stop: the user stops the service (the TUI, setup, self-update and API v1 clients call it by this name; the
 * service's own service.stop does the same). Sessions are not ended: their agents still count as watching and their
 * clients resume them when the service runs again.
 */
final class ServerMethods extends Methods
{
    protected function routes(): array
    {
        return [
            'server.stop' => function (Call $call): array {
                $this->state->requireUser($call->connection, 'Only the user stops the server (aibus serve:stop).');
                // Answer first; the service stops right after.
                $this->state->timers()->after(0.1, fn () => $this->state->stopService());

                return ['stopping' => true, 'pid' => getmypid()];
            },
        ];
    }
}
