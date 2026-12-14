<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Client\ServerClient;
use App\Console\Kernel;
use RuntimeException;

/**
 * The MCP process's one connection to the aibus server, opened on the first bus tool call. Which AI it is comes from the
 * MCP client's name (config aibus.clients); any other client names itself with bus_session (agent: claude@matthijs).
 */
class BusConnection
{
    private ?string $clientName = null;

    private ?ServerClient $client = null;

    public function setClientName(?string $name): void
    {
        $this->clientName = $name;
    }

    /**
     * The AI of a client aibus knows by its name (config aibus.clients), or null: then the AI names itself with
     * bus_session (agent: claude@matthijs).
     */
    public function ai(): ?string
    {
        $clients = (array) config('aibus.clients');

        return $clients[$this->clientName ?? ''] ?? null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = [], float $timeout = 15.0): array
    {
        $this->client ??= $this->newClient();

        return $this->client->call($method, array_filter($params, fn ($value) => $value !== null && $value !== ''), $timeout);
    }

    public function defaultSession(): ?string
    {
        $this->hello();

        return $this->client?->defaultSession();
    }

    /**
     * @return array<string, mixed>
     */
    public function hello(): array
    {
        $this->client ??= $this->newClient();

        return $this->client->hello();
    }

    private function newClient(): ServerClient
    {
        if (! Kernel::isSetUp()) {
            throw new RuntimeException('aibus is not set up yet: ask your user to run `aibus setup`.');
        }

        return new ServerClient(array_filter(['client' => 'mcp', 'name' => $this->clientName ?? 'mcp', 'ai' => $this->ai()], fn ($value) => $value !== null));
    }
}
