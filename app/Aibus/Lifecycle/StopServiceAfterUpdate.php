<?php

declare(strict_types=1);

namespace App\Aibus\Lifecycle;

use App\Aibus\Bus\BusException;
use App\Aibus\Client\BusClient;
use RuntimeException;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Client\ConnectionLost;
use Throwable;

/**
 * After self-update: stops the running aibus server, so the next command (or launchd) starts the new version. The
 * connection is opened and used before the swap: after it, only code that is already loaded may run.
 */
final class StopServiceAfterUpdate implements AfterUpdate
{
    private ?BusClient $client = null;

    private bool $stopped = false;

    public function prepare(): void
    {
        // Loaded now: after the swap, only classes that are already loaded may be used.
        class_exists(BusException::class);
        class_exists(RuntimeException::class);
        // The client needs it to connect again, when the server restarted during the download.
        class_exists(ConnectionLost::class);

        try {
            $client = new BusClient(['client' => 'cli', 'name' => 'aibus self-update'], autostart: false);
            $client->call('status');
            $this->client = $client;
        } catch (Throwable) {
            $this->client = null;
        }
    }

    public function afterSwap(): void
    {
        if (! $this->client instanceof BusClient) {
            return;
        }
        try {
            $this->client->call('server.stop');
            $this->stopped = true;
        } catch (Throwable) {
            // It stops (and launchd starts the new one) when it next fails to load a class.
        }
    }

    public function message(): string
    {
        // The common package adds that the AI sessions have to be restarted.
        return $this->stopped ? "Stopped the aibus server; the next command (or launchd) starts the new version.\n" : '';
    }
}
