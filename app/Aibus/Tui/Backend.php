<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use RuntimeException;

/**
 * Where the TUI gets its data: the server's API (requests) and the events it pushes.
 */
interface Backend
{
    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array;

    /**
     * Stops the server and starts it again (launchd starts it by itself when the service is installed).
     *
     * @throws RuntimeException when it does not come back
     */
    public function restartServer(): void;

    /**
     * The events pushed since the last call; never blocks.
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array;
}
