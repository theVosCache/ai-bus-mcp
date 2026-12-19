<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Bus\BusException;
use App\Aibus\Client\BusClient;
use App\Aibus\Server\AibusService;
use Illuminate\Support\Sleep;
use RuntimeException;
use stdClass;

/**
 * The TUI's link to the aibus server: a BusClient for requests and a second, non-blocking connection that subscribed
 * to every event.
 */
final class ServerBackend implements Backend
{
    private readonly BusClient $client;

    /** @var resource|null */
    private $events = null;

    private string $buffer = '';

    public function __construct()
    {
        $this->client = new BusClient(['client' => 'tui', 'name' => 'aibus tui']);
        $this->client->hello();
        $this->subscribe();
    }

    public function call(string $method, array $params = []): array
    {
        return $this->client->call($method, $params);
    }

    public function restartServer(): void
    {
        try {
            $this->client->call('server.stop', [], 5);
        } catch (BusException|RuntimeException) {
            // Not running, or already going away: start it below.
        }
        $this->client->close();
        if (is_resource($this->events)) {
            fclose($this->events);
        }
        $this->events = null;

        $socket = AibusService::socketFile();
        $until = microtime(true) + 5;
        while (file_exists($socket) && microtime(true) < $until) {
            Sleep::usleep(50_000);
        }

        if (! is_file(AibusService::launchAgentPlist())) {
            BusClient::startServer();
        }

        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            $stream = @stream_socket_client('unix://'.$socket, $errno, $error, 1);
            if (is_resource($stream)) {
                fclose($stream);
                $this->client->hello();
                $this->subscribe();

                return;
            }
            Sleep::usleep(100_000);
        }

        throw new RuntimeException('The aibus server did not start again. Start it with `aibus serve:start`.');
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
        $stream = @stream_socket_client('unix://'.AibusService::socketFile(), $errno, $error, 2);
        if ($stream === false) {
            $this->events = null;

            return;
        }

        fwrite($stream, json_encode(['id' => 1, 'method' => 'hello', 'params' => ['api' => AibusService::API, 'client' => 'tui', 'name' => 'aibus tui events']])."\n");
        fwrite($stream, json_encode(['id' => 2, 'method' => 'subscribe', 'params' => new stdClass])."\n");
        stream_set_blocking($stream, false);
        $this->events = $stream;
        $this->buffer = '';
    }
}
