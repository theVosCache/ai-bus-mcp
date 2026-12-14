<?php

declare(strict_types=1);

namespace App\Tui;

use App\Client\ServerClient;
use App\Server\Server;

/**
 * The TUI's link to the aibus server: a ServerClient for requests and a second, non-blocking connection that subscribed
 * to every event.
 */
final class ServerBackend implements Backend
{
    private readonly ServerClient $client;

    /** @var resource|null */
    private $events = null;

    private string $buffer = '';

    public function __construct()
    {
        $this->client = new ServerClient(['client' => 'tui', 'name' => 'aibus tui']);
        $this->client->hello();
        $this->subscribe();
    }

    public function call(string $method, array $params = []): array
    {
        return $this->client->call($method, $params);
    }

    public function events(): array
    {
        if (is_resource($this->events)) {
            $chunk = fread($this->events, 65536);
            if ($chunk !== false) {
                $this->buffer .= $chunk;
            }
        }

        // The server went away (a restart): subscribe again, and say so, so the screen loads everything again.
        if (! is_resource($this->events) || feof($this->events)) {
            $this->subscribe();

            return is_resource($this->events) ? [['event' => 'reconnected', 'data' => []]] : [];
        }

        $events = [];
        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 1);
            $message = json_decode($line, true);
            if (is_array($message) && isset($message['event'])) {
                $events[] = $message;
            }
        }

        return $events;
    }

    private function subscribe(): void
    {
        $stream = @stream_socket_client('unix://'.Server::socketPath(), $errno, $error, 2);
        if ($stream === false) {
            $this->events = null;

            return;
        }

        fwrite($stream, json_encode(['id' => 1, 'method' => 'hello', 'params' => ['api' => 1, 'client' => 'tui', 'name' => 'aibus tui events']])."\n");
        fwrite($stream, json_encode(['id' => 2, 'method' => 'subscribe', 'params' => new \stdClass])."\n");
        stream_set_blocking($stream, false);
        $this->events = $stream;
        $this->buffer = '';
    }
}
