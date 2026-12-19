<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Aibus\Tui\Backend;
use TheVosCache\McpSuite\Service\Server\Connection;

/**
 * The TUI's backend on the in-process aibus service: requests as a tui client, events collected from its subscription.
 */
final class ApiBackend implements Backend
{
    private Connection $connection;

    /** @var list<array<string, mixed>> */
    private array $queue = [];

    /** How often the screen asked to restart the server. */
    public int $restarts = 0;

    public function __construct(private readonly InProcessApi $api)
    {
        $this->connection = $api->connect('tui', push: function (array $payload) {
            $this->queue[] = $payload;
        }, name: 'test tui');
        $api->handle($this->connection, 'subscribe', []);
    }

    public function call(string $method, array $params = []): array
    {
        $result = $this->api->handle($this->connection, $method, $params);

        return is_array($result) ? $result : [];
    }

    public function restartServer(): void
    {
        $this->restarts++;
    }

    public function events(): array
    {
        $events = $this->queue;
        $this->queue = [];

        return $events;
    }
}
